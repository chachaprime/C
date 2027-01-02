require('dotenv').config({ path: process.env.ENV_FILE || '.env' });
const express = require('express');
const helmet = require('helmet');
const cors = require('cors');
const rateLimit = require('express-rate-limit');
const mysql = require('mysql2/promise');
const { createClient } = require('redis');
const nodemailer = require('nodemailer');
const bcrypt = require('bcryptjs');
const jwt = require('jsonwebtoken');
const path = require('path');
const crypto = require('crypto');
const fs = require('fs');
const multer = require('multer');
const lianlianGlobal = require('./lianlian-global');

if (!process.env.JWT_SECRET || process.env.JWT_SECRET.length < 32) throw new Error('JWT_SECRET must be set to a random value of at least 32 characters.');
const app = express();
app.set('trust proxy', 1);
app.use(helmet({ contentSecurityPolicy: false }));
app.use(cors({ origin: process.env.APP_URL || false }));
app.use(express.json({ limit: '1mb' }));
app.use(express.static(path.join(__dirname, '../public')));
const uploadDir = path.join(__dirname, '../public/uploads');
fs.mkdirSync(uploadDir, { recursive: true });
const upload = multer({ storage: multer.diskStorage({ destination: (_req,_file,cb)=>cb(null,uploadDir), filename: (_req,file,cb)=>cb(null, crypto.randomUUID()+path.extname(file.originalname).toLowerCase()) }), limits: { fileSize: 8*1024*1024, files: 12 }, fileFilter: (_req,file,cb)=>cb(null, ['image/jpeg','image/png','image/webp','image/avif'].includes(file.mimetype)) });
const csvUpload = multer({ storage: multer.memoryStorage(), limits: { fileSize: 2*1024*1024, files: 1 }, fileFilter: (_req,file,cb)=>cb(null, file.mimetype==='text/csv' || /\.csv$/i.test(file.originalname)) });
app.use(express.static(path.join(__dirname, '../../frontend')));
const authLimiter = rateLimit({ windowMs: 15 * 60 * 1000, limit: 8, standardHeaders: true, legacyHeaders: false });
app.use('/api/auth', authLimiter);
const pool = mysql.createPool({ host: process.env.MYSQL_HOST || '127.0.0.1', port: +(process.env.MYSQL_PORT || 3306), user: process.env.MYSQL_USER, password: process.env.MYSQL_PASSWORD, database: process.env.MYSQL_DATABASE, waitForConnections: true, connectionLimit: 10, decimalNumbers: true, allowPublicKeyRetrieval: true });
const redis = createClient({ url: process.env.REDIS_URL || 'redis://127.0.0.1:6379' });
redis.on('error', err => console.error('Redis error:', err.message));
const mailer = nodemailer.createTransport({ host: process.env.SMTP_HOST, port: +(process.env.SMTP_PORT || 587), secure: process.env.SMTP_SECURE === 'true', auth: { user: process.env.SMTP_USER, pass: process.env.SMTP_PASSWORD } });
const asyncRoute = fn => (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);
const slugify = s => s.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 130);
const roles = { owner: ['*'], admin: ['*'], catalog: ['catalog'], orders: ['orders'], support: ['orders','customers'] };
function requireAuth(req, res, next) {
  const token = (req.headers.authorization || '').replace(/^Bearer\s+/i, '');
  try { req.user = jwt.verify(token, process.env.JWT_SECRET); next(); }
  catch { res.status(401).json({ error: 'Authentication required.' }); }
}
function requireAdmin(permission) {
  return (req, res, next) => {
    if (!req.user || !req.user.adminId) return res.status(403).json({ error: 'Admin access required.' });
    const allowed = roles[req.user.role] || [];
    if (!allowed.includes('*') && !allowed.includes(permission)) return res.status(403).json({ error: 'Insufficient permission.' });
    next();
  };
}
async function releasePendingOrderStock(orderId, reason='Payment could not be initiated.') {
  const conn=await pool.getConnection();
  try { await conn.beginTransaction();
    const [tx]=await conn.execute("SELECT id,status FROM payment_transactions WHERE order_id=? AND status IN ('pending','created') ORDER BY id DESC LIMIT 1 FOR UPDATE",[orderId]);
    if(!tx.length){await conn.rollback();return false;}
    const [items]=await conn.execute('SELECT product_id,variant_id,quantity FROM order_items WHERE order_id=? FOR UPDATE',[orderId]);
    for(const item of items){if(item.variant_id)await conn.execute('UPDATE product_variants SET stock_qty=stock_qty+? WHERE id=?',[item.quantity,item.variant_id]);else if(item.product_id)await conn.execute('UPDATE products SET stock_qty=stock_qty+? WHERE id=?',[item.quantity,item.product_id]);}
    await conn.execute("UPDATE payment_transactions SET status='failed' WHERE id=?",[tx[0].id]);
    const [redemptions]=await conn.execute('SELECT coupon_id FROM coupon_redemptions WHERE order_id=? FOR UPDATE',[orderId]);
    if(redemptions.length){await conn.execute('UPDATE coupons SET used_count=GREATEST(used_count-1,0) WHERE id=?',[redemptions[0].coupon_id]);await conn.execute('DELETE FROM coupon_redemptions WHERE order_id=?',[orderId]);}
    await conn.execute("UPDATE orders SET payment_status='failed',status='cancelled' WHERE id=? AND status='pending'",[orderId]);
    await conn.execute("INSERT INTO order_events (order_id,event_type,title,description) VALUES (?,'payment','Payment initiation failed',?)",[orderId,String(reason).slice(0,500)]);
    await conn.commit();return true;
  } catch(e){await conn.rollback();throw e;} finally{conn.release();}
}


async function resolveCoupon(conn,code,subtotal) {
  if(!code)return {coupon:null,discount:0};
  const normalized=String(code).trim().toUpperCase();
  if(!/^[A-Z0-9_-]{3,40}$/.test(normalized))throw Object.assign(new Error('Invalid coupon code.'),{status:400});
  const [rows]=await conn.execute('SELECT id,code,discount_type,discount_value,min_order_amount,max_discount_amount,usage_limit,used_count,starts_at,ends_at,active FROM coupons WHERE code=? FOR UPDATE',[normalized]);
  if(!rows.length)throw Object.assign(new Error('Coupon code is not valid.'),{status:400});
  const c=rows[0],now=Date.now();
  if(!c.active||(c.starts_at&&new Date(c.starts_at).getTime()>now)||(c.ends_at&&new Date(c.ends_at).getTime()<now)||(c.usage_limit!==null&&Number(c.used_count)>=Number(c.usage_limit)))throw Object.assign(new Error('This coupon is expired or no longer available.'),{status:400});
  if(subtotal<Number(c.min_order_amount))throw Object.assign(new Error(`Minimum order for this coupon is ${Number(c.min_order_amount).toFixed(2)}.`),{status:400});
  let discount=c.discount_type==='percentage'?subtotal*Number(c.discount_value)/100:Number(c.discount_value);
  if(c.max_discount_amount!==null)discount=Math.min(discount,Number(c.max_discount_amount));
  discount=Math.min(subtotal,Math.max(0,Number(discount.toFixed(2))));
  return {coupon:c,discount};
}

// Customer checkout: prices and inventory are always resolved server-side.
app.get('/api/payments/lianlian/readiness', (_req,res) => {
  const c = lianlianGlobal.getConfig();
  const merchantStatus = (process.env.LIANLIAN_MERCHANT_STATUS || 'pending').toLowerCase();
  const configured = lianlianGlobal.isConfigured();
  res.json({
    provider:'lianlian-global-acquiring',
    integration:'hosted-cashier',
    configured,
    mode:c.mode,
    merchant_status:merchantStatus,
    live_enabled:c.mode==='production' && merchantStatus==='approved' && configured,
    sandbox_enabled:c.mode==='sandbox' && configured,
    cod_enabled:false,
    payment_methods:'all merchant-enabled methods; LianLian hosted cashier controls availability',
    message:merchantStatus!=='approved'
      ? 'Merchant application is pending. Sandbox can be configured with test merchant credentials; production remains locked.'
      : 'Merchant approval is recorded. Complete LianLian certification and end-to-end tests before production.'
  });
});
app.post('/api/checkout', requireAuth, asyncRoute(async (req,res) => {
  if(!req.user.customerId) return res.status(403).json({error:'Customer account required.'});
  const items=Array.isArray(req.body.items)?req.body.items:[];
  const a=req.body.shipping_address||{};
  if(!items.length||items.length>50)return res.status(400).json({error:'Cart must contain 1–50 line items.'});
  const required=['recipient_name','phone','country_code','city','address_line1'];
  if(required.some(k=>!String(a[k]||'').trim()))return res.status(400).json({error:'Complete recipient, phone, country, city and street address.'});
  if(!/^[A-Z]{2}$/.test(String(a.country_code)))return res.status(400).json({error:'Country code must be a two-letter ISO code.'});
  if(!lianlianGlobal.isConfigured())return res.status(503).json({error:'LianLian Global Acquiring merchant credentials and RSA keys are not configured.',code:'LIANLIAN_SETUP_REQUIRED'});
  const cfg=lianlianGlobal.getConfig();
  if(cfg.mode==='production' && (process.env.LIANLIAN_MERCHANT_STATUS||'pending').toLowerCase()!=='approved')
    return res.status(503).json({error:'LianLian merchant approval is pending. Production checkout is locked.',code:'LIANLIAN_MERCHANT_PENDING'});
  const conn=await pool.getConnection();
  let orderId=null, orderNumber=null, resolved=[], customer=null, grand=0, currency='',discount=0,coupon=null;
  try {
    await conn.beginTransaction();
    const [customers]=await conn.execute('SELECT id,email,name,phone FROM customers WHERE id=?',[req.user.customerId]);
    if(!customers.length){await conn.rollback();return res.status(401).json({error:'Customer account not found.'});}
    customer=customers[0];
    let subtotal=0;
    for(const item of items){
      const qty=Number(item.quantity),variantId=item.variant_id?Number(item.variant_id):null,productId=Number(item.product_id);
      if(!Number.isInteger(qty)||qty<1||qty>99||!Number.isInteger(productId)||productId<1)throw Object.assign(new Error('Invalid cart item.'),{status:400});
      if(variantId){
        const [rows]=await conn.execute("SELECT v.id AS variant_id,v.product_id,v.sku,v.option_summary,v.price,v.stock_qty,p.name,p.description FROM product_variants v JOIN products p ON p.id=v.product_id WHERE v.id=? AND v.product_id=? AND v.active=1 AND p.status='active' FOR UPDATE",[variantId,productId]);
        if(!rows.length)throw Object.assign(new Error('A selected product variant is unavailable.'),{status:409});
        const x=rows[0];if(x.stock_qty<qty)throw Object.assign(new Error(`Insufficient stock for ${x.name} (${x.option_summary}).`),{status:409});
        subtotal+=Number(x.price)*qty;resolved.push({product_id:productId,variant_id:variantId,name:x.name,description:x.description,sku:x.sku,price:Number(x.price),quantity:qty,option_summary:x.option_summary});
      }else{
        const [rows]=await conn.execute("SELECT id,name,description,sku,price,stock_qty FROM products WHERE id=? AND status='active' FOR UPDATE",[productId]);
        if(!rows.length)throw Object.assign(new Error('A product is unavailable.'),{status:409});
        const x=rows[0];if(x.stock_qty<qty)throw Object.assign(new Error(`Insufficient stock for ${x.name}.`),{status:409});
        subtotal+=Number(x.price)*qty;resolved.push({product_id:productId,variant_id:null,name:x.name,description:x.description,sku:x.sku,price:Number(x.price),quantity:qty,option_summary:null});
      }
    }
    const shipping=0;
    currency=String(process.env.STORE_CURRENCY||'USD').toUpperCase();
    if(!/^[A-Z]{3}$/.test(currency))throw new Error('STORE_CURRENCY must be a three-letter ISO currency code.');
    const couponResult=await resolveCoupon(conn,req.body.coupon_code,subtotal);coupon=couponResult.coupon;discount=couponResult.discount;
    grand=Number((subtotal+shipping-discount).toFixed(2));
    orderNumber=`CH-${Date.now().toString(36).toUpperCase()}-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
    const merchantTransactionId=`CH${Date.now()}${crypto.randomBytes(5).toString('hex').toUpperCase()}`.slice(0,64);
    const address={recipient_name:String(a.recipient_name).trim(),phone:String(a.phone).trim(),country_code:a.country_code,state_region:a.state_region||'',city:String(a.city).trim(),postal_code:a.postal_code||'',address_line1:String(a.address_line1).trim(),address_line2:a.address_line2||''};
    const [order]=await conn.execute("INSERT INTO orders (order_number,customer_id,customer_email,status,subtotal,shipping_total,discount_total,coupon_id,grand_total,currency,shipping_address,payment_method,payment_status) VALUES (?,?,?,'pending',?,?,?,?,?,?,?,'lianlian','pending')",[orderNumber,req.user.customerId,customer.email,subtotal,shipping,discount,coupon?coupon.id:null,grand,currency,JSON.stringify(address)]);
    orderId=order.insertId;
    if(coupon){await conn.execute('INSERT INTO coupon_redemptions (coupon_id,order_id,customer_id,discount_amount) VALUES (?,?,?,?)',[coupon.id,orderId,req.user.customerId,discount]);await conn.execute('UPDATE coupons SET used_count=used_count+1 WHERE id=?',[coupon.id]);}
    for(const x of resolved){
      await conn.execute('INSERT INTO order_items (order_id,product_id,variant_id,product_name,sku,unit_price,quantity) VALUES (?,?,?,?,?,?,?)',[orderId,x.product_id,x.variant_id,x.name+(x.option_summary?` — ${x.option_summary}`:''),x.sku,x.price,x.quantity]);
      // Reserve inventory while payment is pending. Failed/expired payment reconciliation must release it once.
      if(x.variant_id)await conn.execute('UPDATE product_variants SET stock_qty=stock_qty-? WHERE id=?',[x.quantity,x.variant_id]);
      else await conn.execute('UPDATE products SET stock_qty=stock_qty-? WHERE id=?',[x.quantity,x.product_id]);
    }
    await conn.execute("INSERT INTO payment_transactions (order_id,provider,provider_reference,merchant_transaction_id,amount,currency,status) VALUES (?,'lianlian',?,?,?,?,'pending')",[orderId,merchantTransactionId,merchantTransactionId,grand,currency]);
    await conn.execute("INSERT INTO order_events (order_id,event_type,title,description) VALUES (?,'payment','LianLian payment initiated','Customer is being redirected to the LianLian Global hosted checkout.')",[orderId]);
    await conn.commit();
    const payment=await lianlianGlobal.createHostedCheckout({
      merchantTransactionId,orderNumber,amount:grand,currency,country:address.country_code,
      customer,shipping:address,products:resolved,siteUrl:process.env.APP_URL
    });
    await pool.execute("UPDATE payment_transactions SET provider_reference=?,status=? WHERE merchant_transaction_id=?",[payment.llTransactionId||merchantTransactionId,payment.paymentStatus==='PS'?'succeeded':'pending',merchantTransactionId]);
    if(payment.paymentStatus==='PS') {
      await pool.execute("UPDATE orders SET payment_status='paid',status='processing' WHERE id=?",[orderId]);
    }
    res.status(201).json({
      created:true,order_id:orderId,order_number:orderNumber,payment_method:'lianlian',
      payment_status:payment.paymentStatus==='PS'?'paid':'pending',
      payment_url:payment.paymentUrl,currency,subtotal,discount_total:discount,grand_total:grand,
      message:'Redirecting to LianLian Global secure checkout.'
    });
  } catch(e) {
    if(conn) { try { await conn.rollback(); } catch {} }
    if(orderId) {
      // Release reserved stock exactly once when the hosted checkout could not be created.
      try { await releasePendingOrderStock(orderId,e.message); } catch(releaseError) { console.error('Stock release failed for order',orderId,releaseError.message); }
    }
    if(e.status)return res.status(e.status).json({error:e.message,code:e.code||'CHECKOUT_FAILED'});
    throw e;
  } finally { conn.release(); }
}));
app.post('/api/payments/lianlian/notify', express.json(), asyncRoute(async (req,res)=>{
  const signature=req.get('signature');
  if(!lianlianGlobal.verifyNotification(req.body,signature))return res.status(401).json({code:'401',message:'invalid signature'});
  const body=req.body||{};
  const merchantTransactionId=body.merchant_transaction_id;
  const paymentStatus=body.payment_data?.payment_status;
  if(!merchantTransactionId || !paymentStatus)return res.status(400).json({code:'400',message:'missing transaction/status'});
  const conn=await pool.getConnection();
  try {
    await conn.beginTransaction();
    const [rows]=await conn.execute('SELECT t.id,t.order_id,t.status,o.payment_status FROM payment_transactions t JOIN orders o ON o.id=t.order_id WHERE t.merchant_transaction_id=? FOR UPDATE',[merchantTransactionId]);
    if(!rows.length){await conn.rollback();return res.status(404).json({code:'404',message:'transaction not found'});}
    if(paymentStatus==='PS' && rows[0].status!=='succeeded') {
      const [txRows]=await conn.execute('SELECT amount,currency FROM payment_transactions WHERE id=?',[rows[0].id]);
      const pd=body.payment_data||{};const paidAmount=pd.payment_amount??pd.order_amount;const paidCurrency=pd.payment_currency_code??pd.order_currency_code;
      if(paidAmount!==undefined && Math.abs(Number(paidAmount)-Number(txRows[0].amount))>0.001){await conn.rollback();return res.status(409).json({code:'409',message:'amount mismatch'});}
      if(paidCurrency && String(paidCurrency).toUpperCase()!==String(txRows[0].currency).toUpperCase()){await conn.rollback();return res.status(409).json({code:'409',message:'currency mismatch'});}
      await conn.execute("UPDATE payment_transactions SET status='succeeded',provider_reference=? WHERE id=?",[body.ll_transaction_id||null,rows[0].id]);
      await conn.execute("UPDATE orders SET payment_status='paid',status='processing' WHERE id=?",[rows[0].order_id]);
      await conn.execute("INSERT INTO order_events (order_id,event_type,title,description) VALUES (?,'payment','Payment confirmed by LianLian','Verified LianLian payment notification received.')",[rows[0].order_id]);
    }
    await conn.commit();
    res.status(200).json({code:'200',message:'success'});
  } catch(e){await conn.rollback();throw e;} finally {conn.release();}
}));
app.get('/api/customer/orders', requireAuth, asyncRoute(async (req,res)=>{
  if(!req.user.customerId)return res.status(403).json({error:'Customer account required.'});
  const [rows]=await pool.execute('SELECT id,order_number,status,subtotal,shipping_total,grand_total,currency,payment_method,payment_status,created_at FROM orders WHERE customer_id=? ORDER BY created_at DESC LIMIT 100',[req.user.customerId]);res.json(rows);
}));
app.get('/api/admin/payments', requireAuth, requireAdmin('orders'), asyncRoute(async (_req,res)=>{
  const [rows]=await pool.query('SELECT t.id,t.order_id,o.order_number,o.customer_email,t.provider,t.provider_reference,t.merchant_transaction_id,t.amount,t.currency,t.status,t.created_at FROM payment_transactions t JOIN orders o ON o.id=t.order_id ORDER BY t.created_at DESC LIMIT 200');res.json(rows);
}));
app.post('/api/admin/payments/:merchantTransactionId/verify', requireAuth, requireAdmin('orders'), asyncRoute(async (req,res)=>{
  const merchantTransactionId=String(req.params.merchantTransactionId||'');
  if(!merchantTransactionId || !lianlianGlobal.isConfigured())return res.status(503).json({error:'LianLian credentials are not configured.'});
  const provider=await lianlianGlobal.queryPayment(merchantTransactionId);
  const orderData=provider.order||{}, paymentData=orderData.payment_data||provider.payment_data||{};
  const status=paymentData.payment_status||orderData.payment_status;
  if(status==='PS'){
    const conn=await pool.getConnection();try{await conn.beginTransaction();
      const [rows]=await conn.execute('SELECT t.id,t.order_id,t.status,t.amount,t.currency,o.status AS order_status FROM payment_transactions t JOIN orders o ON o.id=t.order_id WHERE t.merchant_transaction_id=? FOR UPDATE',[merchantTransactionId]);
      if(!rows.length){await conn.rollback();return res.status(404).json({error:'Local transaction not found.'});}
      const t=rows[0];
      const providerAmount=paymentData.payment_amount??paymentData.order_amount??orderData.payment_amount;
      const providerCurrency=paymentData.payment_currency_code??paymentData.order_currency_code??orderData.order_currency_code;
      if(providerAmount!==undefined && Math.abs(Number(providerAmount)-Number(t.amount))>0.001)throw new Error('Provider amount does not match local order amount.');
      if(providerCurrency && String(providerCurrency).toUpperCase()!==String(t.currency).toUpperCase())throw new Error('Provider currency does not match local order currency.');
      if(t.status!=='succeeded'){
        await conn.execute("UPDATE payment_transactions SET status='succeeded',provider_reference=COALESCE(?,provider_reference) WHERE id=?",[orderData.ll_transaction_id||provider.ll_transaction_id||null,t.id]);
        await conn.execute("UPDATE orders SET payment_status='paid',status=IF(status='pending','processing',status) WHERE id=?",[t.order_id]);
        await conn.execute("INSERT INTO order_events (order_id,event_type,title,description,created_by_admin_id) VALUES (?,'payment','Payment verified with LianLian','Admin-triggered provider query confirmed payment.',?)",[t.order_id,req.user.adminId]);
      }
      await conn.commit();
    }catch(e){await conn.rollback();throw e;}finally{conn.release();}
  }
  res.json({verified:true,payment_status:status||'unknown',provider_status:status||null});
}));
app.get('/api/admin/inventory', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res)=>{
  const [products]=await pool.query("SELECT p.id,p.name,p.sku,p.stock_qty,p.status,p.price,'product' AS item_type FROM products p WHERE p.status<>'archived' UNION ALL SELECT v.id,CONCAT(p.name,' — ',v.option_summary) AS name,v.sku,v.stock_qty,IF(v.active=1,'active','archived') AS status,v.price,'variant' AS item_type FROM product_variants v JOIN products p ON p.id=v.product_id WHERE v.active=1 ORDER BY stock_qty ASC LIMIT 300");
  res.json(products);
}));
app.patch('/api/admin/inventory/:type/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const type=req.params.type, id=Number(req.params.id), qty=Number(req.body.stock_qty);
  if(!Number.isInteger(id)||id<1||!Number.isInteger(qty)||qty<0||qty>10000000||!['product','variant'].includes(type))return res.status(400).json({error:'Valid inventory item and non-negative integer stock are required.'});
  const table=type==='variant'?'product_variants':'products';const [r]=await pool.execute(`UPDATE ${table} SET stock_qty=? WHERE id=?`,[qty,id]);if(!r.affectedRows)return res.status(404).json({error:'Inventory item not found.'});res.json({updated:true,stock_qty:qty});
}));
app.get('/api/admin/customers', requireAuth, requireAdmin('customers'), asyncRoute(async (req,res)=>{
  const q=String(req.query.q||'').trim();const [rows]=await pool.execute("SELECT c.id,c.name,c.email,c.phone,c.created_at,COUNT(o.id) AS orders_count,COALESCE(SUM(CASE WHEN o.payment_status='paid' THEN o.grand_total ELSE 0 END),0) AS lifetime_value,MAX(o.created_at) AS last_order_at FROM customers c LEFT JOIN orders o ON o.customer_id=c.id WHERE (?='' OR c.name LIKE CONCAT('%',?,'%') OR c.email LIKE CONCAT('%',?,'%') OR c.phone LIKE CONCAT('%',?,'%')) GROUP BY c.id ORDER BY c.created_at DESC LIMIT 300",[q,q,q,q]);res.json(rows);
}));
app.get('/api/admin/reports', requireAuth, requireAdmin('orders'), asyncRoute(async (_req,res)=>{
  const [daily]=await pool.query("SELECT DATE(created_at) AS day,currency,COUNT(*) AS orders_count,SUM(grand_total) AS gross_sales,SUM(payment_status='paid') AS paid_orders FROM orders WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 29 DAY) GROUP BY DATE(created_at),currency ORDER BY day");
  const [top]=await pool.query("SELECT oi.product_name,SUM(oi.quantity) AS units_sold,SUM(oi.quantity*oi.unit_price) AS gross_sales FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.payment_status='paid' GROUP BY oi.product_id,oi.product_name ORDER BY units_sold DESC LIMIT 10");
  res.json({daily,top_products:top});
}));
app.get('/api/health', asyncRoute(async (_req, res) => {
  const [rows] = await pool.query('SELECT 1 AS db_ok');
  res.json({ status: 'ok', service: 'CHACHA API', database: rows[0].db_ok === 1, redis: redis.isReady });
}));
app.post('/api/auth/request-otp', asyncRoute(async (req, res) => {
  const email = String(req.body.email || '').trim().toLowerCase();
  const purpose = req.body.purpose || 'customer_login';
  if (!/^\S+@\S+\.\S+$/.test(email) || !['admin_login','customer_login','password_reset'].includes(purpose)) return res.status(400).json({ error: 'Valid email and purpose are required.' });
  if (purpose === 'admin_login') {
    const [admins] = await pool.execute('SELECT id FROM admins WHERE email=? AND active=1', [email]);
    if (!admins.length) return res.json({ message: 'If the account is eligible, a verification code has been sent.' });
  }
  const [recent] = await pool.execute('SELECT id FROM otp_codes WHERE email=? AND purpose=? AND created_at>DATE_SUB(NOW(), INTERVAL 60 SECOND) LIMIT 1', [email, purpose]);
  if (recent.length) return res.status(429).json({ error: 'Please wait before requesting another code.' });
  const code = String(crypto.randomInt(100000, 1000000));
  const hash = await bcrypt.hash(code, 10);
  const minutes = Math.min(Math.max(+(process.env.OTP_TTL_MINUTES || 5), 2), 10);
  await pool.execute('UPDATE otp_codes SET consumed_at=NOW() WHERE email=? AND purpose=? AND consumed_at IS NULL', [email, purpose]);
  await pool.execute('INSERT INTO otp_codes (email,code_hash,purpose,expires_at) VALUES (?,?,?,DATE_ADD(NOW(), INTERVAL ? MINUTE))', [email, hash, purpose, minutes]);
  await mailer.sendMail({ from: process.env.MAIL_FROM || 'CHACHA <no-reply@chachaprime.com>', to: email, subject: 'Your CHACHA verification code', text: `Your CHACHA verification code is ${code}. It expires in ${minutes} minutes. Do not share this code.` });
  res.json({ message: 'If the address is eligible, a verification code has been sent.' });
}));
app.post('/api/auth/verify-otp', asyncRoute(async (req, res) => {
  const email = String(req.body.email || '').trim().toLowerCase();
  const code = String(req.body.code || '');
  const purpose = req.body.purpose || 'customer_login';
  if (!/^\S+@\S+\.\S+$/.test(email) || !/^\d{6}$/.test(code) || !['admin_login','customer_login','password_reset'].includes(purpose)) return res.status(400).json({ error: 'Valid email, purpose and six-digit code are required.' });
  const [rows] = await pool.execute('SELECT * FROM otp_codes WHERE email=? AND purpose=? AND consumed_at IS NULL AND expires_at>NOW() ORDER BY id DESC LIMIT 1', [email, purpose]);
  if (!rows.length || !(await bcrypt.compare(code, rows[0].code_hash))) return res.status(401).json({ error: 'Invalid or expired verification code.' });
  if (purpose === 'admin_login') {
    const [admins] = await pool.execute('SELECT id,name,email,role FROM admins WHERE email=? AND active=1', [email]);
    if (!admins.length) return res.status(403).json({ error: 'Admin account is not active.' });
    await pool.execute('UPDATE otp_codes SET consumed_at=NOW() WHERE id=?', [rows[0].id]);
    const admin = admins[0];
    const token = jwt.sign({ adminId: admin.id, email: admin.email, role: admin.role }, process.env.JWT_SECRET, { expiresIn: '8h', issuer: 'chacha' });
    return res.json({ verified: true, token, user: { name: admin.name, email: admin.email, role: admin.role }, expiresIn: 28800 });
  }
  if (purpose === 'customer_login') {
    const conn=await pool.getConnection();
    try {
      await conn.beginTransaction();
      const [customers] = await conn.execute('SELECT id,name,email,phone FROM customers WHERE email=? FOR UPDATE', [email]);
      let c;
      if (!customers.length) {
        const name=String(req.body.name||'').trim().slice(0,120);
        const phone=String(req.body.phone||'').trim().slice(0,40);
        if(name.length<2){await conn.rollback();return res.status(400).json({verified:false,error:'For first-time registration, enter your full name before verifying.'});}
        const [created]=await conn.execute('INSERT INTO customers (name,email,phone) VALUES (?,?,?)',[name,email,phone||null]);
        c={id:created.insertId,name,email,phone:phone||null};
      } else c=customers[0];
      await conn.execute('UPDATE otp_codes SET consumed_at=NOW() WHERE id=?',[rows[0].id]);
      await conn.commit();
      const token = jwt.sign({ customerId: c.id, email: c.email }, process.env.JWT_SECRET, { expiresIn: '30d', issuer: 'chacha' });
      return res.json({ verified: true, token, user: c, expiresIn: 2592000 });
    } catch(e){await conn.rollback();throw e;} finally{conn.release();}
  }
  return res.status(409).json({ error: 'Password recovery is not enabled yet.' });
}));


// Customer wishlist: all records are scoped to the authenticated customer.
app.get('/api/customer/wishlist',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [rows]=await pool.execute("SELECT w.id,w.product_id,p.name,p.slug,p.price,p.compare_at_price,p.stock_qty,(SELECT image_url FROM product_images i WHERE i.product_id=p.id ORDER BY i.sort_order,i.id LIMIT 1) AS image_url,w.created_at FROM customer_wishlist w JOIN products p ON p.id=w.product_id WHERE w.customer_id=? AND p.status='active' ORDER BY w.created_at DESC",[req.user.customerId]);res.json(rows);
}));
app.post('/api/customer/wishlist',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const id=Number(req.body.product_id);if(!Number.isInteger(id)||id<1)return res.status(400).json({error:'Valid product is required.'});
  const [[product]]=await pool.execute("SELECT id FROM products WHERE id=? AND status='active'",[id]);if(!product)return res.status(404).json({error:'Product not found.'});
  await pool.execute('INSERT IGNORE INTO customer_wishlist (customer_id,product_id) VALUES (?,?)',[req.user.customerId,id]);res.status(201).json({saved:true});
}));
app.delete('/api/customer/wishlist/:productId',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [r]=await pool.execute('DELETE FROM customer_wishlist WHERE customer_id=? AND product_id=?',[req.user.customerId,req.params.productId]);res.json({removed:r.affectedRows>0});
}));

// Customer account: profile, saved addresses and order history.
function requireCustomer(req,res,next){if(!req.user||!req.user.customerId)return res.status(403).json({error:'Customer account required.'});next();}
app.get('/api/customer/me',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [[customer]]=await pool.execute('SELECT id,name,email,phone,created_at FROM customers WHERE id=?',[req.user.customerId]);
  if(!customer)return res.status(404).json({error:'Customer account not found.'});
  res.json(customer);
}));
app.patch('/api/customer/me',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const name=String(req.body.name||'').trim().slice(0,120),phone=String(req.body.phone||'').trim().slice(0,40);
  if(name.length<2)return res.status(400).json({error:'Enter your full name.'});
  await pool.execute('UPDATE customers SET name=?,phone=? WHERE id=?',[name,phone||null,req.user.customerId]);
  const [[customer]]=await pool.execute('SELECT id,name,email,phone,created_at FROM customers WHERE id=?',[req.user.customerId]);res.json(customer);
}));
app.get('/api/customer/addresses',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [rows]=await pool.execute('SELECT id,label,recipient_name,phone,country_code,country,state_region AS region,city,postal_code,address_line1,address_line2,is_default,created_at FROM customer_addresses WHERE customer_id=? ORDER BY is_default DESC,id DESC',[req.user.customerId]);res.json(rows);
}));
app.post('/api/customer/addresses',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const b=req.body||{}, required=['recipient_name','phone','country_code','city','address_line1'];
  if(required.some(k=>!String(b[k]||'').trim())||!/^[A-Z]{2}$/.test(String(b.country_code||'')))return res.status(400).json({error:'Recipient, phone, two-letter country code, city and street address are required.'});
  const conn=await pool.getConnection();try{await conn.beginTransaction();const [[count]]=await conn.execute('SELECT COUNT(*) AS n FROM customer_addresses WHERE customer_id=?',[req.user.customerId]);const makeDefault=!!b.is_default||Number(count.n)===0;if(makeDefault)await conn.execute('UPDATE customer_addresses SET is_default=0 WHERE customer_id=?',[req.user.customerId]);const [r]=await conn.execute('INSERT INTO customer_addresses (customer_id,label,recipient_name,phone,country_code,country,state_region,city,postal_code,address_line1,address_line2,is_default) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[req.user.customerId,String(b.label||'Home').slice(0,40),String(b.recipient_name).trim().slice(0,120),String(b.phone).trim().slice(0,40),String(b.country_code),String(b.country||'').slice(0,100),String(b.region||'').slice(0,100),String(b.city).trim().slice(0,100),String(b.postal_code||'').slice(0,30),String(b.address_line1).trim().slice(0,240),String(b.address_line2||'').slice(0,240),makeDefault?1:0]);await conn.commit();res.status(201).json({id:r.insertId,created:true});}catch(e){await conn.rollback();throw e;}finally{conn.release();}
}));
app.patch('/api/customer/addresses/:id',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const id=Number(req.params.id);if(!Number.isInteger(id)||id<1)return res.status(400).json({error:'Invalid address.'});
  const b=req.body||{},fields=['label','recipient_name','phone','country_code','country','region','city','postal_code','address_line1','address_line2'];const allowed={};for(const f of fields)if(b[f]!==undefined)allowed[f]=String(b[f]).trim();if(!Object.keys(allowed).length&&!('is_default'in b))return res.status(400).json({error:'No changes supplied.'});
  const conn=await pool.getConnection();try{await conn.beginTransaction();const [[a]]=await conn.execute('SELECT id FROM customer_addresses WHERE id=? AND customer_id=? FOR UPDATE',[id,req.user.customerId]);if(!a){await conn.rollback();return res.status(404).json({error:'Address not found.'});}if(b.is_default)await conn.execute('UPDATE customer_addresses SET is_default=0 WHERE customer_id=?',[req.user.customerId]);if(Object.keys(allowed).length){const cols=Object.keys(allowed);const dbCols=cols.map(k=>k==='region'?'state_region':k);await conn.execute(`UPDATE customer_addresses SET ${dbCols.map(k=>`${k}=?`).join(',')} WHERE id=? AND customer_id=?`,[...cols.map(k=>allowed[k]),id,req.user.customerId]);}if(b.is_default)await conn.execute('UPDATE customer_addresses SET is_default=1 WHERE id=?',[id]);await conn.commit();res.json({updated:true});}catch(e){await conn.rollback();throw e;}finally{conn.release();}
}));
app.delete('/api/customer/addresses/:id',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [r]=await pool.execute('DELETE FROM customer_addresses WHERE id=? AND customer_id=?',[req.params.id,req.user.customerId]);if(!r.affectedRows)return res.status(404).json({error:'Address not found.'});res.json({deleted:true});
}));
app.get('/api/customer/orders',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [rows]=await pool.execute('SELECT id,order_number,status,payment_status,subtotal,shipping_total,grand_total,currency,created_at,public_tracking_token FROM orders WHERE customer_id=? ORDER BY created_at DESC LIMIT 100',[req.user.customerId]);res.json(rows);
}));
app.get('/api/customer/orders/:id',requireAuth,requireCustomer,asyncRoute(async(req,res)=>{
  const [[order]]=await pool.execute('SELECT id,order_number,status,payment_status,subtotal,shipping_total,grand_total,currency,shipping_address,created_at,public_tracking_token FROM orders WHERE id=? AND customer_id=?',[req.params.id,req.user.customerId]);if(!order)return res.status(404).json({error:'Order not found.'});
  const [items]=await pool.execute('SELECT product_name,sku,unit_price,quantity FROM order_items WHERE order_id=? ORDER BY id',[order.id]);
  const [shipments]=await pool.execute('SELECT carrier_name,service_name,tracking_number,tracking_url,shipment_status,shipped_at,delivered_at FROM order_shipments WHERE order_id=? ORDER BY created_at DESC',[order.id]);
  const [events]=await pool.execute('SELECT event_type,title,description,created_at FROM order_events WHERE order_id=? ORDER BY created_at DESC,id DESC',[order.id]);res.json({order,items,shipments,events});
}));

// Public storefront configuration and currently published promotional banners.
app.get('/api/storefront/config', asyncRoute(async (_req,res)=>{
  const [rows]=await pool.query("SELECT setting_key,setting_value FROM store_settings WHERE is_public=1");
  res.json(Object.fromEntries(rows.map(x=>[x.setting_key,x.setting_value])));
}));
app.get('/api/storefront/banners', asyncRoute(async (_req,res)=>{
  const [rows]=await pool.query("SELECT id,title,subtitle,image_url,link_url,button_text,placement,sort_order FROM storefront_banners WHERE active=1 AND (starts_at IS NULL OR starts_at<=NOW()) AND (ends_at IS NULL OR ends_at>=NOW()) ORDER BY sort_order,id DESC");
  res.json(rows);
}));

app.get('/api/categories', asyncRoute(async (_req, res) => { const [rows] = await pool.query('SELECT id,parent_id,name,slug,description,image_url FROM categories WHERE active=1 ORDER BY sort_order,name'); res.json(rows); }));

// Public product search: bounded, parameterized search across product name, SKU and description.
app.get('/api/search',asyncRoute(async(req,res)=>{
  const q=String(req.query.q||'').trim().slice(0,100);if(q.length<2)return res.json([]);
  const limit=Math.min(Math.max(parseInt(req.query.limit||'24',10)||24,1),48),like=`%${q.replace(/[\\%_]/g,'\\$&')}%`;
  const [rows]=await pool.execute("SELECT p.id,p.name,p.slug,p.sku,p.price,p.compare_at_price,p.stock_qty,(SELECT image_url FROM product_images i WHERE i.product_id=p.id ORDER BY i.sort_order,i.id LIMIT 1) AS image_url FROM products p WHERE p.status='active' AND (p.name LIKE ? OR p.sku LIKE ? OR p.description LIKE ?) ORDER BY CASE WHEN p.name LIKE ? THEN 0 ELSE 1 END,p.created_at DESC LIMIT ?",[like,like,like,`${q}%`,limit]);
  res.json(rows);
}));
app.get('/api/products', asyncRoute(async (req, res) => {
  const limit = Math.min(Math.max(parseInt(req.query.limit || '24',10) || 24,1),100);
  const page = Math.max(parseInt(req.query.page || '1',10) || 1,1);
  const offset = (page-1)*limit;
  const categoryId=req.query.category_id?Number(req.query.category_id):null;
  if(categoryId!==null&&(!Number.isInteger(categoryId)||categoryId<1))return res.status(400).json({error:'Invalid category.'});
  const [rows] = await pool.execute("SELECT p.id,p.name,p.slug,p.sku,p.description,p.price,p.compare_at_price,p.stock_qty,p.category_id,(SELECT image_url FROM product_images i WHERE i.product_id=p.id ORDER BY i.sort_order,i.id LIMIT 1) AS image_url FROM products p WHERE p.status='active' AND (? IS NULL OR p.category_id=?) ORDER BY p.created_at DESC LIMIT ? OFFSET ?", [categoryId,categoryId,limit,offset]);
  res.json(rows);
}));
app.get('/api/products/:slug', asyncRoute(async (req,res) => {
  const [[product]]=await pool.execute("SELECT p.id,p.name,p.slug,p.sku,p.description,p.price,p.compare_at_price,p.stock_qty,p.category_id,c.name AS category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.slug=? AND p.status='active'",[req.params.slug]);
  if(!product)return res.status(404).json({error:'Product not found.'});
  const [images]=await pool.execute('SELECT image_url,sort_order FROM product_images WHERE product_id=? ORDER BY sort_order,id',[product.id]);
  const [specifications]=await pool.execute('SELECT spec_group,spec_name,spec_value,display_order FROM product_specifications WHERE product_id=? AND is_public=1 ORDER BY display_order,id',[product.id]);
  const [variants]=await pool.execute('SELECT id,sku,barcode,option_summary,price,compare_at_price,stock_qty,weight_grams FROM product_variants WHERE product_id=? AND active=1 ORDER BY id',[product.id]);
  const ids=variants.map(v=>v.id);let options=[];if(ids.length){const marks=ids.map(()=>'?').join(',');[options]=await pool.execute(`SELECT pvv.variant_id,g.code AS group_code,g.name AS group_name,av.id AS value_id,av.value_name,av.value_code,av.swatch_hex,av.image_url FROM product_variant_values pvv JOIN attribute_values av ON av.id=pvv.attribute_value_id JOIN attribute_groups g ON g.id=av.group_id WHERE pvv.variant_id IN (${marks}) AND av.active=1 ORDER BY g.name,av.sort_order`,ids);}
  res.json({...product,images,specifications,variants:variants.map(v=>({...v,options:options.filter(o=>o.variant_id===v.id)}))});
}));
// Marketing: single-store coupon codes and homepage banner placements.
app.get('/api/admin/marketing', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res)=>{
  const [coupons]=await pool.query("SELECT id,code,discount_type,discount_value,min_order_amount,max_discount_amount,usage_limit,used_count,starts_at,ends_at,active,created_at FROM coupons ORDER BY created_at DESC");
  const [banners]=await pool.query("SELECT id,title,subtitle,image_url,link_url,button_text,placement,sort_order,starts_at,ends_at,active,created_at FROM storefront_banners ORDER BY sort_order,id DESC");
  res.json({coupons,banners});
}));
app.post('/api/admin/coupons', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const code=String(req.body.code||'').trim().toUpperCase().replace(/[^A-Z0-9_-]/g,'').slice(0,40);
  const type=req.body.discount_type,value=Number(req.body.discount_value),min=Number(req.body.min_order_amount||0);
  const limit=req.body.usage_limit===''||req.body.usage_limit==null?null:Number(req.body.usage_limit);
  if(code.length<3||!['percentage','fixed'].includes(type)||!Number.isFinite(value)||value<=0||(type==='percentage'&&value>100)||!Number.isFinite(min)||min<0||(limit!==null&&(!Number.isInteger(limit)||limit<1)))return res.status(400).json({error:'Enter a valid code, discount, minimum order and usage limit.'});
  const max=req.body.max_discount_amount?Number(req.body.max_discount_amount):null;if(max!==null&&(!Number.isFinite(max)||max<=0))return res.status(400).json({error:'Maximum discount must be greater than zero.'});
  const [r]=await pool.execute('INSERT INTO coupons (code,discount_type,discount_value,min_order_amount,max_discount_amount,usage_limit,starts_at,ends_at,active) VALUES (?,?,?,?,?,?,?,?,?)',[code,type,value,min,max,limit,req.body.starts_at||null,req.body.ends_at||null,req.body.active===false?0:1]);
  res.status(201).json({id:r.insertId,code});
}));
app.patch('/api/admin/coupons/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const [r]=await pool.execute('UPDATE coupons SET active=? WHERE id=?',[req.body.active?1:0,req.params.id]);if(!r.affectedRows)return res.status(404).json({error:'Coupon not found.'});res.json({updated:true,active:!!req.body.active});
}));
app.delete('/api/admin/coupons/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const [r]=await pool.execute('DELETE FROM coupons WHERE id=? AND used_count=0',[req.params.id]);if(!r.affectedRows)return res.status(409).json({error:'Coupon not found or already used. Deactivate it instead.'});res.json({deleted:true});
}));
app.post('/api/admin/banners', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const title=String(req.body.title||'').trim().slice(0,160),image=String(req.body.image_url||'').trim(),placement=String(req.body.placement||'home_hero');
  if(!title||!image||!['home_hero','home_promo','category'].includes(placement))return res.status(400).json({error:'Banner title, image URL and valid placement are required.'});
  try{const u=new URL(image);if(u.protocol!=='https:')throw new Error();}catch{return res.status(400).json({error:'Banner image must be a valid HTTPS URL.'});}
  const link=String(req.body.link_url||'').trim();if(link){try{const u=new URL(link);if(u.protocol!=='https:')throw new Error();}catch{return res.status(400).json({error:'Banner link must be a valid HTTPS URL.'});}}
  const [r]=await pool.execute('INSERT INTO storefront_banners (title,subtitle,image_url,link_url,button_text,placement,sort_order,starts_at,ends_at,active) VALUES (?,?,?,?,?,?,?,?,?,?)',[title,String(req.body.subtitle||'').slice(0,240),image,link||null,String(req.body.button_text||'Shop now').slice(0,40),placement,Number(req.body.sort_order||0),req.body.starts_at||null,req.body.ends_at||null,req.body.active===false?0:1]);res.status(201).json({id:r.insertId});
}));
app.patch('/api/admin/banners/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const [r]=await pool.execute('UPDATE storefront_banners SET active=? WHERE id=?',[req.body.active?1:0,req.params.id]);if(!r.affectedRows)return res.status(404).json({error:'Banner not found.'});res.json({updated:true,active:!!req.body.active});
}));
app.delete('/api/admin/banners/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const [r]=await pool.execute('DELETE FROM storefront_banners WHERE id=?',[req.params.id]);if(!r.affectedRows)return res.status(404).json({error:'Banner not found.'});res.json({deleted:true});
}));
const editableStoreSettings=new Set(['store_name','store_tagline','support_email','support_phone','default_currency','announcement_bar','shipping_policy_url','returns_policy_url','instagram_url','facebook_url','tiktok_url']);
app.get('/api/admin/settings', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res)=>{
  const [rows]=await pool.query('SELECT setting_key,setting_value,is_public,updated_at FROM store_settings ORDER BY setting_key');
  res.json({settings:rows,payment:{provider:'LianLian Global Acquiring',mode:process.env.LIANLIAN_MODE||'sandbox',merchant_status:process.env.LIANLIAN_MERCHANT_STATUS||'pending',credentials_configured:lianlianGlobal.isConfigured(),secrets_visible:false}});
}));
app.put('/api/admin/settings', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const entries=Object.entries(req.body||{});if(!entries.length||entries.length>30)return res.status(400).json({error:'Provide 1–30 settings.'});
  const conn=await pool.getConnection();try{await conn.beginTransaction();for(const [key,raw] of entries){if(!editableStoreSettings.has(key))throw Object.assign(new Error(`Setting is not editable: ${key}`),{status:400});const value=String(raw??'').trim().slice(0,1000);if(key==='default_currency'&&!/^[A-Z]{3}$/.test(value.toUpperCase()))throw Object.assign(new Error('Default currency must be a three-letter ISO code.'),{status:400});if(key==='support_email'&&value&&!/^\S+@\S+\.\S+$/.test(value))throw Object.assign(new Error('Enter a valid support email.'),{status:400});if(key.endsWith('_url')&&value){try{const u=new URL(value);if(u.protocol!=='https:')throw new Error();}catch{throw Object.assign(new Error(`${key} must be a valid HTTPS URL.`),{status:400});}}const stored=key==='default_currency'?value.toUpperCase():value;const isPublic=['store_name','store_tagline','announcement_bar','default_currency','support_email','support_phone','shipping_policy_url','returns_policy_url','instagram_url','facebook_url','tiktok_url'].includes(key)?1:0;await conn.execute('INSERT INTO store_settings (setting_key,setting_value,is_public) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_public=VALUES(is_public)',[key,stored,isPublic]);}await conn.commit();res.json({saved:true,count:entries.length});}catch(e){await conn.rollback();throw e;}finally{conn.release();}
}));

app.get('/api/admin/summary', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res) => {
  const [[p]] = await pool.query("SELECT COUNT(*) AS total_products, COALESCE(SUM(stock_qty),0) AS units_in_stock, SUM(status='active') AS active_products, SUM(status='draft') AS draft_products FROM products");
  const [[o]] = await pool.query("SELECT COUNT(*) AS total_orders, COALESCE(SUM(CASE WHEN payment_status='paid' THEN grand_total ELSE 0 END),0) AS gross_sales, SUM(status='pending') AS pending_orders, SUM(status='processing') AS processing_orders FROM orders");
  const [[c]] = await pool.query('SELECT COUNT(*) AS total_customers FROM customers');
  const [[low]] = await pool.query('SELECT COUNT(*) AS low_stock_products FROM products WHERE status=\'active\' AND stock_qty<=5');
  const [recent] = await pool.query('SELECT id,order_number,customer_email,status,payment_status,grand_total,currency,created_at FROM orders ORDER BY created_at DESC LIMIT 8');
  const [sales] = await pool.query("SELECT DATE(created_at) AS day, currency, SUM(grand_total) AS total FROM orders WHERE payment_status='paid' AND created_at>=DATE_SUB(CURDATE(),INTERVAL 6 DAY) GROUP BY DATE(created_at),currency ORDER BY day");
  res.json({ ...p, ...o, ...c, ...low, recent_orders:recent, sales_last_7_days:sales });
}));
app.get('/api/admin/categories', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res) => { const [rows]=await pool.query('SELECT id,parent_id,name,slug,description,image_url,active,sort_order FROM categories ORDER BY sort_order,name'); res.json(rows); }));
app.post('/api/admin/categories', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const { name, parent_id = null, description = '', image_url = null, sort_order = 0 } = req.body;
  if (!name?.trim()) return res.status(400).json({error:'Category name is required.'});
  const slug = slugify(name) + '-' + crypto.randomBytes(2).toString('hex');
  const [result] = await pool.execute('INSERT INTO categories (parent_id,name,slug,description,image_url,sort_order) VALUES (?,?,?,?,?,?)',[parent_id,name.trim(),slug,description,image_url,sort_order]);
  res.status(201).json({id:result.insertId,name,slug});
}));
app.put('/api/admin/categories/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const {name,parent_id=null,description='',image_url=null,sort_order=0,active=true}=req.body;
  if (!name?.trim()) return res.status(400).json({error:'Category name is required.'});
  const [r]=await pool.execute('UPDATE categories SET name=?,parent_id=?,description=?,image_url=?,sort_order=?,active=? WHERE id=?',[name.trim(),parent_id,description,image_url,sort_order,!!active,req.params.id]);
  if (!r.affectedRows) return res.status(404).json({error:'Category not found.'}); res.json({updated:true});
}));
app.delete('/api/admin/categories/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => { const [r]=await pool.execute('UPDATE categories SET active=0 WHERE id=?',[req.params.id]); if(!r.affectedRows)return res.status(404).json({error:'Category not found.'}); res.json({archived:true}); }));
app.get('/api/admin/products', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res)=>{const [rows]=await pool.query('SELECT p.id,p.category_id,c.name AS category_name,p.name,p.slug,p.sku,p.brand,p.description,p.price,p.compare_at_price,p.stock_qty,p.status,p.created_at,(SELECT image_url FROM product_images i WHERE i.product_id=p.id ORDER BY i.sort_order,i.id LIMIT 1) AS image_url FROM products p LEFT JOIN categories c ON c.id=p.category_id ORDER BY p.created_at DESC');res.json(rows);}));
app.post('/api/admin/products', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const {name,category_id=null,sku=null,description='',short_description=null,brand=null,product_type='physical',price,compare_at_price=null,stock_qty=0,status='draft',seo_title=null,meta_description=null,shipping_weight_grams=null,package_length_mm=null,package_width_mm=null,package_height_mm=null,shipping_class=null,processing_time=null}=req.body;
  if (!name?.trim() || !Number.isFinite(Number(price)) || Number(price)<0 || !Number.isInteger(Number(stock_qty)) || Number(stock_qty)<0 || !['draft','active','archived'].includes(status) || !['physical','digital'].includes(product_type)) return res.status(400).json({error:'Enter a product name, valid price, stock quantity, product type and status.'});
  const slug=slugify(name)+'-'+crypto.randomBytes(2).toString('hex');
  const [r]=await pool.execute('INSERT INTO products (category_id,name,slug,sku,description,short_description,brand,product_type,price,compare_at_price,stock_qty,status,seo_title,meta_description,shipping_weight_grams,package_length_mm,package_width_mm,package_height_mm,shipping_class,processing_time) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[category_id,name.trim(),slug,sku,description,short_description,brand,product_type,price,compare_at_price,stock_qty,status,seo_title,meta_description,shipping_weight_grams,package_length_mm,package_width_mm,package_height_mm,shipping_class,processing_time]);
  res.status(201).json({id:r.insertId,slug});
}));
app.put('/api/admin/products/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const {name,category_id=null,sku=null,description='',short_description=null,brand=null,product_type='physical',price,compare_at_price=null,stock_qty=0,status='draft',seo_title=null,meta_description=null,shipping_weight_grams=null,package_length_mm=null,package_width_mm=null,package_height_mm=null,shipping_class=null,processing_time=null}=req.body;
  if(!name?.trim()||!Number.isFinite(Number(price))||Number(price)<0||!Number.isInteger(Number(stock_qty))||Number(stock_qty)<0||!['draft','active','archived'].includes(status)||!['physical','digital'].includes(product_type))return res.status(400).json({error:'Invalid product data.'});
  const [r]=await pool.execute('UPDATE products SET name=?,category_id=?,sku=?,description=?,short_description=?,brand=?,product_type=?,price=?,compare_at_price=?,stock_qty=?,status=?,seo_title=?,meta_description=?,shipping_weight_grams=?,package_length_mm=?,package_width_mm=?,package_height_mm=?,shipping_class=?,processing_time=? WHERE id=?',[name.trim(),category_id,sku,description,short_description,brand,product_type,price,compare_at_price,stock_qty,status,seo_title,meta_description,shipping_weight_grams,package_length_mm,package_width_mm,package_height_mm,shipping_class,processing_time,req.params.id]);
  if(!r.affectedRows)return res.status(404).json({error:'Product not found.'});res.json({updated:true});
}));
app.delete('/api/admin/products/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{const [r]=await pool.execute("UPDATE products SET status='archived' WHERE id=?",[req.params.id]);if(!r.affectedRows)return res.status(404).json({error:'Product not found.'});res.json({archived:true});}));
app.get('/api/admin/orders', requireAuth, requireAdmin('orders'), asyncRoute(async (req,res)=>{
  const page=Math.max(1,parseInt(req.query.page||'1',10)||1), limit=Math.min(100,Math.max(1,parseInt(req.query.limit||'25',10)||25));
  const status=String(req.query.status||'').trim(), q=String(req.query.q||'').trim();
  const where=[],args=[];
  if(status && ['pending','paid','processing','shipped','delivered','cancelled','refunded'].includes(status)){where.push('o.status=?');args.push(status);}
  if(q){where.push('(o.order_number LIKE ? OR o.customer_email LIKE ?)');args.push(`%${q}%`,`%${q}%`);}
  const clause=where.length?'WHERE '+where.join(' AND '):'';
  const [[count]]=await pool.query(`SELECT COUNT(*) AS total FROM orders o ${clause}`,args);
  const [rows]=await pool.query(`SELECT o.id,o.order_number,o.customer_email,o.status,o.subtotal,o.shipping_total,o.grand_total,o.currency,o.created_at,COUNT(oi.id) AS item_count FROM orders o LEFT JOIN order_items oi ON oi.order_id=o.id ${clause} GROUP BY o.id ORDER BY o.created_at DESC LIMIT ? OFFSET ?`,[...args,limit,(page-1)*limit]);
  res.json({data:rows,pagination:{page,limit,total:Number(count.total),pages:Math.ceil(Number(count.total)/limit)}});
}));
app.get('/api/admin/orders/:id', requireAuth, requireAdmin('orders'), asyncRoute(async (req,res)=>{
  const [[order]]=await pool.execute('SELECT id,order_number,customer_id,customer_email,status,subtotal,shipping_total,grand_total,currency,shipping_address,public_tracking_token,created_at FROM orders WHERE id=?',[req.params.id]);
  if(!order)return res.status(404).json({error:'Order not found.'});
  const [items]=await pool.execute('SELECT id,product_id,product_name,sku,unit_price,quantity FROM order_items WHERE order_id=? ORDER BY id',[order.id]);
  const [shipments]=await pool.execute('SELECT id,carrier_name,service_name,tracking_number,tracking_url,shipment_status,shipped_at,delivered_at,created_at FROM order_shipments WHERE order_id=? ORDER BY created_at DESC',[order.id]);
  const [events]=await pool.execute('SELECT event_type,title,description,created_at FROM order_events WHERE order_id=? ORDER BY created_at DESC,id DESC',[order.id]);
  res.json({order,items,shipments,events});
}));
app.patch('/api/admin/orders/:id/status', requireAuth, requireAdmin('orders'), asyncRoute(async (req,res)=>{
  const next=String(req.body.status||'');
  const allowed=['pending','paid','processing','shipped','delivered','cancelled','refunded'];
  if(!allowed.includes(next))return res.status(400).json({error:'Invalid order status.'});
  const conn=await pool.getConnection();
  try{
    await conn.beginTransaction();
    const [[order]]=await conn.execute('SELECT id,status FROM orders WHERE id=? FOR UPDATE',[req.params.id]);
    if(!order){await conn.rollback();return res.status(404).json({error:'Order not found.'});}
    const transitions={pending:['paid','processing','cancelled'],paid:['processing','refunded','cancelled'],processing:['shipped','cancelled'],shipped:['delivered','refunded'],delivered:['refunded'],cancelled:[],refunded:[]};
    if(order.status!==next && !transitions[order.status]?.includes(next)){await conn.rollback();return res.status(409).json({error:`Status cannot change from ${order.status} to ${next}.`});}
    await conn.execute('UPDATE orders SET status=? WHERE id=?',[next,order.id]);
    await conn.execute('INSERT INTO order_events (order_id,event_type,title,description,created_by_admin_id) VALUES (?,?,?,?,?)',[order.id,'status_change',`Order ${next}`,String(req.body.note||`Order status changed from ${order.status} to ${next}.`).slice(0,500),req.user.adminId]);
    await conn.commit();res.json({updated:true,status:next});
  }catch(e){await conn.rollback();throw e;}finally{conn.release();}
}));
app.get('/api/track/:token', asyncRoute(async (req,res)=>{
  const token=String(req.params.token||'');if(!/^[a-f0-9]{48}$/.test(token))return res.status(404).json({error:'Tracking page not found.'});
  const [[order]]=await pool.execute('SELECT order_number,status,currency,created_at FROM orders WHERE public_tracking_token=?',[token]);
  if(!order)return res.status(404).json({error:'Tracking page not found.'});
  const [shipments]=await pool.execute('SELECT carrier_name,service_name,tracking_number,tracking_url,shipment_status,shipped_at,delivered_at,created_at FROM order_shipments WHERE order_id=(SELECT id FROM orders WHERE public_tracking_token=?) ORDER BY created_at DESC',[token]);
  const [events]=await pool.execute("SELECT title,description,created_at FROM order_events WHERE order_id=(SELECT id FROM orders WHERE public_tracking_token=?) AND event_type IN ('status_change','shipment') ORDER BY created_at DESC LIMIT 30",[token]);
  res.json({order,shipments,events});
}));

// Reusable option libraries and variant matrix
app.get('/api/admin/attribute-libraries', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res) => {
  const [groups] = await pool.query('SELECT id,name,code,display_type FROM attribute_groups ORDER BY name');
  const [values] = await pool.query('SELECT id,group_id,value_name,value_code,swatch_hex,image_url,sort_order,active FROM attribute_values ORDER BY group_id,sort_order,value_name');
  res.json(groups.map(g => ({...g, values: values.filter(v => v.group_id === g.id)})));
}));
app.post('/api/admin/attribute-libraries/:groupCode/values', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const {value_name,value_code,swatch_hex=null,image_url=null,sort_order=0}=req.body;
  if(!String(value_name||'').trim() || !/^[a-z0-9-]{1,100}$/.test(String(value_code||'')) || (swatch_hex && !/^#[0-9a-fA-F]{6}$/.test(swatch_hex))) return res.status(400).json({error:'Valid value name, code and optional hex swatch are required.'});
  const [groups]=await pool.execute('SELECT id FROM attribute_groups WHERE code=?',[req.params.groupCode]);
  if(!groups.length)return res.status(404).json({error:'Attribute group not found.'});
  const [r]=await pool.execute('INSERT INTO attribute_values (group_id,value_name,value_code,swatch_hex,image_url,sort_order) VALUES (?,?,?,?,?,?)',[groups[0].id,value_name.trim(),value_code,swatch_hex,image_url,Number(sort_order)||0]);
  res.status(201).json({id:r.insertId});
}));
app.put('/api/admin/attribute-values/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const {value_name,value_code,swatch_hex=null,image_url=null,sort_order=0,active=true}=req.body;
  if(!String(value_name||'').trim() || !/^[a-z0-9-]{1,100}$/.test(String(value_code||'')) || (swatch_hex && !/^#[0-9a-fA-F]{6}$/.test(swatch_hex)))return res.status(400).json({error:'Invalid attribute value.'});
  const [r]=await pool.execute('UPDATE attribute_values SET value_name=?,value_code=?,swatch_hex=?,image_url=?,sort_order=?,active=? WHERE id=?',[value_name.trim(),value_code,swatch_hex,image_url,Number(sort_order)||0,!!active,req.params.id]);
  if(!r.affectedRows)return res.status(404).json({error:'Attribute value not found.'});res.json({updated:true});
}));
app.get('/api/admin/products/:id/variants', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const [variants]=await pool.execute('SELECT id,product_id,sku,barcode,option_summary,price,compare_at_price,cost,stock_qty,weight_grams,active FROM product_variants WHERE product_id=? ORDER BY id',[req.params.id]);
  if(!variants.length)return res.json([]);
  const ids=variants.map(v=>v.id), marks=ids.map(()=>'?').join(',');
  const [links]=await pool.execute(`SELECT pvv.variant_id,av.id AS value_id,av.value_name,av.value_code,av.swatch_hex,g.code AS group_code,g.name AS group_name FROM product_variant_values pvv JOIN attribute_values av ON av.id=pvv.attribute_value_id JOIN attribute_groups g ON g.id=av.group_id WHERE pvv.variant_id IN (${marks}) ORDER BY g.name,av.sort_order`,ids);
  res.json(variants.map(v=>({...v,options:links.filter(x=>x.variant_id===v.id)})));
}));
app.post('/api/admin/products/:id/variants', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const {sku,barcode=null,option_summary,price,compare_at_price=null,cost=null,stock_qty=0,weight_grams=null,attribute_value_ids=[]}=req.body;
  if(!String(sku||'').trim()||!String(option_summary||'').trim()||!Number.isFinite(Number(price))||Number(price)<0||!Number.isInteger(Number(stock_qty))||Number(stock_qty)<0||!Array.isArray(attribute_value_ids))return res.status(400).json({error:'Invalid variant data.'});
  const conn=await pool.getConnection();
  try{await conn.beginTransaction();const [p]=await conn.execute('SELECT id FROM products WHERE id=?',[req.params.id]);if(!p.length){await conn.rollback();return res.status(404).json({error:'Product not found.'});}
    const [r]=await conn.execute('INSERT INTO product_variants (product_id,sku,barcode,option_summary,price,compare_at_price,cost,stock_qty,weight_grams) VALUES (?,?,?,?,?,?,?,?,?)',[req.params.id,sku.trim(),barcode,option_summary.trim(),price,compare_at_price,cost,stock_qty,weight_grams]);
    const ids=[...new Set(attribute_value_ids.map(Number))].filter(Number.isInteger);if(ids.length){const [valid]=await conn.query(`SELECT id FROM attribute_values WHERE active=1 AND id IN (${ids.map(()=>'?').join(',')})`,ids);if(valid.length!==ids.length)throw new Error('One or more selected option values are unavailable.');for(const id of ids)await conn.execute('INSERT INTO product_variant_values (variant_id,attribute_value_id) VALUES (?,?)',[r.insertId,id]);}
    await conn.commit();res.status(201).json({id:r.insertId});
  }catch(e){await conn.rollback();if(e.code==='ER_DUP_ENTRY')return res.status(409).json({error:'Variant SKU already exists.'});throw e;}finally{conn.release();}
}));
app.put('/api/admin/variants/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const {sku,barcode=null,option_summary,price,compare_at_price=null,cost=null,stock_qty=0,weight_grams=null,active=true,attribute_value_ids=[]}=req.body;
  if(!String(sku||'').trim()||!String(option_summary||'').trim()||!Number.isFinite(Number(price))||Number(price)<0||!Number.isInteger(Number(stock_qty))||Number(stock_qty)<0||!Array.isArray(attribute_value_ids))return res.status(400).json({error:'Invalid variant data.'});
  const conn=await pool.getConnection();try{await conn.beginTransaction();const [r]=await conn.execute('UPDATE product_variants SET sku=?,barcode=?,option_summary=?,price=?,compare_at_price=?,cost=?,stock_qty=?,weight_grams=?,active=? WHERE id=?',[sku.trim(),barcode,option_summary.trim(),price,compare_at_price,cost,stock_qty,weight_grams,!!active,req.params.id]);if(!r.affectedRows){await conn.rollback();return res.status(404).json({error:'Variant not found.'});}
    await conn.execute('DELETE FROM product_variant_values WHERE variant_id=?',[req.params.id]);const ids=[...new Set(attribute_value_ids.map(Number))].filter(Number.isInteger);if(ids.length){const [valid]=await conn.query(`SELECT id FROM attribute_values WHERE active=1 AND id IN (${ids.map(()=>'?').join(',')})`,ids);if(valid.length!==ids.length)throw new Error('One or more selected option values are unavailable.');for(const id of ids)await conn.execute('INSERT INTO product_variant_values (variant_id,attribute_value_id) VALUES (?,?)',[req.params.id,id]);}await conn.commit();res.json({updated:true});
  }catch(e){await conn.rollback();if(e.code==='ER_DUP_ENTRY')return res.status(409).json({error:'Variant SKU already exists.'});throw e;}finally{conn.release();}
}));
app.post('/api/admin/products/:id/images', requireAuth, requireAdmin('catalog'), upload.array('images',12), asyncRoute(async (req,res) => {
  const [products]=await pool.execute('SELECT id FROM products WHERE id=?',[req.params.id]);
  if(!products.length){ for(const f of (req.files||[])) fs.unlink(f.path,()=>{}); return res.status(404).json({error:'Product not found.'}); }
  if(!req.files?.length)return res.status(400).json({error:'Choose at least one supported image (JPEG, PNG, WebP or AVIF).'});
  const [existing]=await pool.execute('SELECT COALESCE(MAX(sort_order),-1) AS max_order FROM product_images WHERE product_id=?',[req.params.id]);
  for(let i=0;i<req.files.length;i++) await pool.execute('INSERT INTO product_images (product_id,image_url,sort_order) VALUES (?,?,?)',[req.params.id,`/uploads/${req.files[i].filename}`,existing[0].max_order+i+1]);
  res.status(201).json({uploaded:req.files.map(f=>({url:`/uploads/${f.filename}`,name:f.originalname}))});
}));
app.delete('/api/admin/product-images/:id', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{ const [rows]=await pool.execute('SELECT image_url FROM product_images WHERE id=?',[req.params.id]); if(!rows.length)return res.status(404).json({error:'Image not found.'}); await pool.execute('DELETE FROM product_images WHERE id=?',[req.params.id]); const file=path.join(uploadDir,path.basename(rows[0].image_url)); fs.unlink(file,()=>{}); res.json({deleted:true}); }));
app.get('/api/admin/products/:id/details', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const [[product]]=await pool.execute('SELECT * FROM products WHERE id=?',[req.params.id]);if(!product)return res.status(404).json({error:'Product not found.'});
  const [[sourcing]]=await pool.execute('SELECT * FROM product_sourcing WHERE product_id=?',[req.params.id]);const [specifications]=await pool.execute('SELECT id,spec_group,spec_name,spec_value,display_order,is_public FROM product_specifications WHERE product_id=? ORDER BY display_order,id',[req.params.id]);const [images]=await pool.execute('SELECT id,image_url,sort_order FROM product_images WHERE product_id=? ORDER BY sort_order,id',[req.params.id]);res.json({product,sourcing:sourcing||{},specifications,images});
}));
app.put('/api/admin/products/:id/sourcing', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  const fields=['supplier_name','supplier_sku','manufacturer','origin_country','hs_code','model_number','purchase_cost','internal_notes'];const vals=fields.map(k=>req.body[k]??null);
  await pool.execute(`INSERT INTO product_sourcing (product_id,${fields.join(',')}) VALUES (${fields.map(()=>'?').join(',')}) ON DUPLICATE KEY UPDATE ${fields.map(k=>`${k}=VALUES(${k})`).join(',')}`,[req.params.id,...vals]);res.json({saved:true});
}));
app.put('/api/admin/products/:id/specifications', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res) => {
  if(!Array.isArray(req.body.specifications))return res.status(400).json({error:'Specifications array required.'});const conn=await pool.getConnection();try{await conn.beginTransaction();const [p]=await conn.execute('SELECT id FROM products WHERE id=?',[req.params.id]);if(!p.length){await conn.rollback();return res.status(404).json({error:'Product not found.'});}await conn.execute('DELETE FROM product_specifications WHERE product_id=?',[req.params.id]);for(let i=0;i<req.body.specifications.length;i++){const x=req.body.specifications[i];if(!String(x.spec_name||'').trim()||!String(x.spec_value||'').trim())throw new Error('Each specification needs a name and value.');await conn.execute('INSERT INTO product_specifications (product_id,spec_group,spec_name,spec_value,display_order,is_public) VALUES (?,?,?,?,?,?)',[req.params.id,x.spec_group||'General',x.spec_name.trim(),x.spec_value.trim(),Number(x.display_order??i),x.is_public!==false]);}await conn.commit();res.json({saved:true,count:req.body.specifications.length});}catch(e){await conn.rollback();throw e;}finally{conn.release();}
}));
app.get('/api/admin/orders/:id/shipments', requireAuth, requireAdmin('orders'), asyncRoute(async (req,res) => {const [rows]=await pool.execute('SELECT id,carrier_name,service_name,tracking_number,tracking_url,shipment_status,shipped_at,delivered_at,created_at FROM order_shipments WHERE order_id=? ORDER BY created_at DESC',[req.params.id]);res.json(rows);}));
app.post('/api/admin/orders/:id/shipments', requireAuth, requireAdmin('orders'), asyncRoute(async (req,res) => {
  const {carrier_name,service_name=null,tracking_number,tracking_url=null,shipment_status='label_created'}=req.body;const allowed=['label_created','picked_up','in_transit','out_for_delivery','delivered','exception','returned'];if(!String(carrier_name||'').trim()||!String(tracking_number||'').trim()||!allowed.includes(shipment_status))return res.status(400).json({error:'Carrier, tracking number and valid shipment status are required.'});if(tracking_url){try{const u=new URL(tracking_url);if(u.protocol!=='https:')throw new Error('https required');}catch{return res.status(400).json({error:'Tracking URL must be a valid HTTPS URL.'});}}const [orders]=await pool.execute('SELECT id FROM orders WHERE id=?',[req.params.id]);if(!orders.length)return res.status(404).json({error:'Order not found.'});const [r]=await pool.execute('INSERT INTO order_shipments (order_id,carrier_name,service_name,tracking_number,tracking_url,shipment_status,shipped_at,delivered_at) VALUES (?,?,?,?,?,?,IF(? IN ("picked_up","in_transit","out_for_delivery","delivered"),NOW(),NULL),IF(?="delivered",NOW(),NULL))',[req.params.id,carrier_name.trim(),service_name,tracking_number.trim(),tracking_url,shipment_status,shipment_status,shipment_status]);const orderStatus=shipment_status==='delivered'?'delivered':shipment_status==='label_created'?'processing':['picked_up','in_transit','out_for_delivery'].includes(shipment_status)?'shipped':null;const token=crypto.randomBytes(24).toString('hex');if(orderStatus)await pool.execute('UPDATE orders SET status=?,public_tracking_token=COALESCE(public_tracking_token,?) WHERE id=?',[orderStatus,token,req.params.id]);else await pool.execute('UPDATE orders SET public_tracking_token=COALESCE(public_tracking_token,?) WHERE id=?',[token,req.params.id]);await pool.execute('INSERT INTO order_events (order_id,event_type,title,description,created_by_admin_id) VALUES (?,?,?,?,?)',[req.params.id,'shipment',`Shipment ${shipment_status.replaceAll('_',' ')}`,`${carrier_name}: ${tracking_number}`,req.user.adminId]);const [[tracking]]=await pool.execute('SELECT public_tracking_token FROM orders WHERE id=?',[req.params.id]);res.status(201).json({id:r.insertId,tracking_url:`/track/${tracking.public_tracking_token}`});
}));


// CSV helpers: supports quoted fields, escaped quotes and commas inside quoted values.
function parseCsv(text) {
  const rows=[]; let row=[], field='', quoted=false;
  for(let i=0;i<text.length;i++) { const ch=text[i];
    if(quoted) { if(ch==='"' && text[i+1]==='"'){field+='"';i++;} else if(ch==='"') quoted=false; else field+=ch; }
    else if(ch==='"') quoted=true; else if(ch===','){row.push(field);field='';} else if(ch==='\n'){row.push(field.replace(/\r$/,''));rows.push(row);row=[];field='';} else field+=ch;
  }
  if(quoted) throw new Error('CSV contains an unclosed quoted field.');
  if(field.length||row.length){row.push(field.replace(/\r$/,''));rows.push(row);}
  if(!rows.length)return [];
  const headers=rows.shift().map(x=>x.trim().toLowerCase());
  return rows.filter(r=>r.some(x=>x.trim())).map(r=>Object.fromEntries(headers.map((h,i)=>[h,(r[i]||'').trim()])));
}
app.get('/api/admin/products/export.csv', requireAuth, requireAdmin('catalog'), asyncRoute(async (_req,res)=>{
  const [rows]=await pool.query('SELECT name,sku,brand,price,compare_at_price,stock_qty,status,description FROM products ORDER BY id DESC');
  const headers=['name','sku','brand','price','compare_at_price','stock_qty','status','description'];
  const cell=v=>{const x=String(v??'');return /[",\n\r]/.test(x)?'"'+x.replace(/"/g,'""')+'"':x;};
  const csv=[headers.join(','),...rows.map(r=>headers.map(h=>cell(r[h])).join(','))].join('\r\n');
  res.setHeader('Content-Type','text/csv; charset=utf-8');res.setHeader('Content-Disposition','attachment; filename="chacha-products.csv"');res.send('\uFEFF'+csv);
}));
app.post('/api/admin/products/import.csv', requireAuth, requireAdmin('catalog'), csvUpload.single('file'), asyncRoute(async (req,res)=>{
  if(!req.file)return res.status(400).json({error:'Upload a CSV file.'});
  const records=parseCsv(req.file.buffer.toString('utf8').replace(/^\uFEFF/,''));
  if(!records.length)return res.status(400).json({error:'CSV has no product rows.'});
  if(records.length>1000)return res.status(413).json({error:'Import is limited to 1,000 products per file.'});
  const required=['name','price']; const headers=Object.keys(records[0]);
  if(required.some(h=>!headers.includes(h)))return res.status(400).json({error:'CSV must include name and price columns.'});
  const created=[],errors=[];
  for(let i=0;i<records.length;i++){
    const x=records[i],price=Number(x.price),stock=Number(x.stock_qty||0),status=x.status||'draft';
    if(!x.name||!Number.isFinite(price)||price<0||!Number.isInteger(stock)||stock<0||!['draft','active'].includes(status)){errors.push({row:i+2,error:'Invalid name, price, stock_qty or status.'});continue;}
    try{
      const slug=slugify(x.name)+'-'+crypto.randomBytes(3).toString('hex');
      const [r]=await pool.execute('INSERT INTO products (name,slug,sku,brand,description,price,compare_at_price,stock_qty,status) VALUES (?,?,?,?,?,?,?,?,?)',[x.name,slug,x.sku||null,x.brand||null,x.description||'',price,x.compare_at_price?Number(x.compare_at_price):null,stock,status]);
      created.push(r.insertId);
    }catch(e){errors.push({row:i+2,error:e.code==='ER_DUP_ENTRY'?'Duplicate SKU or product slug.':'Could not save product.'});}
  }
  res.status(errors.length?207:201).json({created:created.length,failed:errors.length,product_ids:created,errors});
}));
app.post('/api/admin/products/bulk-status', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const ids=Array.isArray(req.body.ids)?[...new Set(req.body.ids.map(Number).filter(x=>Number.isInteger(x)&&x>0))]:[];
  const status=req.body.status;
  if(!ids.length||ids.length>500||!['active','draft','archived'].includes(status))return res.status(400).json({error:'Provide 1–500 product IDs and a valid status.'});
  const [r]=await pool.query(`UPDATE products SET status=? WHERE id IN (${ids.map(()=>'?').join(',')})`,[status,...ids]);
  res.json({updated:r.affectedRows,status});
}));
app.put('/api/admin/product-images/reorder', requireAuth, requireAdmin('catalog'), asyncRoute(async (req,res)=>{
  const items=req.body.items;
  if(!Array.isArray(items)||items.length>100)return res.status(400).json({error:'Provide an image order list.'});
  const conn=await pool.getConnection();try{await conn.beginTransaction();for(let i=0;i<items.length;i++){const id=Number(items[i].id);if(!Number.isInteger(id)||id<1)throw new Error('Invalid image ID.');await conn.execute('UPDATE product_images SET sort_order=? WHERE id=?',[Number(items[i].sort_order??i),id]);}await conn.commit();res.json({saved:true});}catch(e){await conn.rollback();throw e;}finally{conn.release();}
}));

app.get('/admin', (_req,res)=>res.sendFile(path.join(__dirname,'../public/admin/index.html')));
app.get('/track/:token', (_req,res)=>res.sendFile(path.join(__dirname,'../../frontend/track.html')));
app.get('/payment/return', (_req,res)=>res.send('<!doctype html><html><meta name="viewport" content="width=device-width,initial-scale=1"><title>CHACHA payment</title><body style="font:16px Arial;max-width:560px;margin:12vh auto;padding:24px;color:#18212b"><h1>Payment response received</h1><p>CHACHA is confirming your payment with LianLian. Do not close or retry payment if you have already completed it. Your order status will update after verified provider confirmation.</p><a href="/">Return to store</a></body></html>'));
app.get('/payment/cancel', (_req,res)=>res.send('<!doctype html><html><meta name="viewport" content="width=device-width,initial-scale=1"><title>CHACHA payment</title><body style="font:16px Arial;max-width:560px;margin:12vh auto;padding:24px;color:#18212b"><h1>Payment not completed</h1><p>Your payment was not confirmed. Check your order status before attempting another payment.</p><a href="/">Return to store</a></body></html>'));
app.get('/', (_req,res)=>res.sendFile(path.join(__dirname,'../../frontend/index.html')));
app.use((err,_req,res,_next)=>{ console.error(err); const status=Number(err.status)||500; res.status(status).json({error:status>=500&&process.env.NODE_ENV==='production'?'Internal server error':err.message}); });
const port=+(process.env.PORT||3000);
(async()=>{ try { await redis.connect(); await pool.query('SELECT 1'); app.listen(port,'0.0.0.0',()=>console.log(`CHACHA API listening on ${port}`)); } catch(e) { console.error('Startup failed:',e.message); process.exit(1); } })();
