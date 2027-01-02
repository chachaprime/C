require('dotenv').config({ path: process.env.ENV_FILE || '.env' });
const mysql = require('mysql2/promise');
const bcrypt = require('bcryptjs');
(async()=>{
  const [,,name,email,password]=process.argv;
  if(!name||!email||!password||password.length<14){console.error('Usage: node scripts/create-owner.js "Owner Name" owner@example.com "Long-Unique-Password" (minimum 14 characters)');process.exit(1);}
  const db=await mysql.createConnection({host:process.env.MYSQL_HOST||'127.0.0.1',port:+(process.env.MYSQL_PORT||3306),user:process.env.MYSQL_USER,password:process.env.MYSQL_PASSWORD,database:process.env.MYSQL_DATABASE});
  const hash=await bcrypt.hash(password,12);
  await db.execute("INSERT INTO admins (name,email,password_hash,role,active) VALUES (?,?,?,'owner',1) ON DUPLICATE KEY UPDATE name=VALUES(name),password_hash=VALUES(password_hash),role='owner',active=1",[name,email.toLowerCase(),hash]);
  await db.end(); console.log('Owner admin provisioned. Sign in using email OTP; configure SMTP first.');
})().catch(e=>{console.error(e.message);process.exit(1)});
