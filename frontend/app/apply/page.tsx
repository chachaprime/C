"use client";
import {FormEvent,useEffect,useMemo,useState} from "react";
import Link from "next/link";

import {apiRequest,getSession} from "@/lib/api";
import {getPortal} from "@/lib/portals";

type Country={id:number;name:string;code:string};
type City={id:number;country_id:number;name:string};
type Doc={key:string;label:string};
const roleMap:Record<string,string>={factory:"factory",supplier:"supplier",distributor:"distributor",rider:"rider",affiliate:"affiliate",influencer:"influencer",pickup:"pickup_point_manager",warehouse:"warehouse_manager",b2b:"b2b_buyer"};
const requiredDocs:Record<string,Doc[]>={
 factory:[{key:"government_id",label:"Government ID"},{key:"business_license",label:"Business licence"},{key:"address_proof",label:"Address proof"}],
 supplier:[{key:"government_id",label:"Government ID"},{key:"business_license",label:"Business licence"},{key:"address_proof",label:"Address proof"}],
 distributor:[{key:"government_id",label:"Government ID"},{key:"business_license",label:"Business licence"},{key:"address_proof",label:"Address proof"}],
 rider:[{key:"government_id",label:"Government ID"},{key:"driving_license",label:"Driving licence"},{key:"vehicle_registration",label:"Vehicle registration"}],
 affiliate:[{key:"government_id",label:"Government ID"},{key:"social_profile",label:"Social profile proof"}],
 influencer:[{key:"government_id",label:"Government ID"},{key:"social_profile",label:"Social profile proof"}],
 pickup:[{key:"government_id",label:"Government ID"},{key:"address_proof",label:"Address proof"}],
 warehouse:[{key:"government_id",label:"Government ID"},{key:"address_proof",label:"Address proof"}],
 b2b:[{key:"government_id",label:"Government ID"},{key:"business_license",label:"Business licence"}]
};
export default function ApplyPage(){
 const [slug,setSlug]=useState("factory");useEffect(()=>{const value=new URLSearchParams(window.location.search).get("portal");if(value)setSlug(value);},[]);const portal=getPortal(slug);
 const role=roleMap[slug];const franchise=slug==="franchise";const docs=requiredDocs[slug]||[];
 const [countries,setCountries]=useState<Country[]>([]);const [cities,setCities]=useState<City[]>([]);
 const [country,setCountry]=useState("");const [city,setCity]=useState("");
 const [form,setForm]=useState({legal_name:"",business_name:"",registration_number:"",phone:"",address:"",website:"",social_url:"",vehicle_type:"",proposed_name:"",contact_name:"",business_plan:""});
 const [uploads,setUploads]=useState<Record<string,File|null>>({});
 const [error,setError]=useState("");const [message,setMessage]=useState("");const [busy,setBusy]=useState(false);
 useEffect(()=>{apiRequest<Country[]>("/countries").then(setCountries).catch(e=>setError(e.message));},[]);
 useEffect(()=>{if(!country){setCities([]);setCity("");return;}const selected=countries.find(c=>String(c.id)===country);if(selected)apiRequest<City[]>(`/cities?country=${selected.code}`).then(setCities).catch(e=>setError(e.message));},[country,countries]);
 const ready=useMemo(()=>!!getSession(),[]);
 if(!portal)return <main className="auth-wrap"><section className="auth-card"><h1>Portal not found</h1><Link href="/">Return to CHACHA</Link></section></main>;
 if(!role&&!franchise)return <main className="auth-wrap"><section className="auth-card"><Link className="brand" href="/">CHACHA</Link><h1 className="section-heading">Account access</h1><p className="section-copy">This workspace uses an assigned CHACHA account rather than a public partner application.</p><Link className="button auth-submit" href="/login">Sign in</Link></section></main>;
 async function submit(e:FormEvent){
  e.preventDefault();setBusy(true);setError("");setMessage("");
  try{
   const token=getSession();if(!token)throw new Error("Please sign in or create an account and verify your email before applying.");
   if(!country||!city)throw new Error("Please select your country and city.");
   if(franchise){
    const result=await apiRequest<{message:string}>("/franchise-applications",{method:"POST",body:JSON.stringify({proposed_name:form.proposed_name,legal_name:form.legal_name,registration_number:form.registration_number||null,country_id:Number(country),city_id:Number(city),contact_name:form.contact_name,email:sessionStorage.getItem("chacha_user")?JSON.parse(sessionStorage.getItem("chacha_user")||"{}").email||"": "",phone:form.phone,address:form.address,business_plan:form.business_plan||null})},token);
    setMessage(result.message);return;
   }
   const mine=await apiRequest<{applications:{id:number;portal_role:string;status:string}[]}>("/portal-applications/mine",{},token);
   const existing=mine.applications.find(item=>item.portal_role===role&&["documents_pending","needs_information"].includes(item.status));
   const result=existing
    ? {application:{id:existing.id}}
    : await apiRequest<{application:{id:number};required_documents:string[]}>("/portal-applications",{method:"POST",body:JSON.stringify({portal_role:role,legal_name:form.legal_name,business_name:form.business_name||null,registration_number:form.registration_number||null,phone:form.phone,country_id:Number(country),city_id:Number(city),address:form.address,profile_data:{website:form.website||null,social_url:form.social_url||null,vehicle_type:form.vehicle_type||null}})},token);
   for(const doc of docs){const file=uploads[doc.key];if(!file)throw new Error(`Please attach: ${doc.label}`);const data=new FormData();data.append("document_type",doc.key);data.append("file",file);await apiRequest(`/portal-applications/${result.application.id}/documents`,{method:"POST",body:data},token);}
   await apiRequest(`/portal-applications/${result.application.id}/submit`,{method:"POST"},token);
   setMessage("Your application and documents have been submitted for CHACHA review.");
  }catch(err){setError(err instanceof Error?err.message:"Could not submit application.");}
  finally{setBusy(false);}
 }
 return <main className="portal-shell"><header className="topbar"><Link className="brand" href="/">CHACHA<small>{portal.name.toUpperCase()}</small></Link><div className="top-actions"><Link className="text-link" href="/my-applications">My applications</Link><Link className="button button-outline" href="/login">Sign in</Link></div></header><section className="content apply-content"><div className="eyebrow">PARTNER ONBOARDING</div><h1 className="section-heading">{franchise?"Franchise application":`Apply to ${portal.name}`}</h1><p className="section-copy">Complete the information carefully. Your application will be reviewed by the CHACHA team. You must use a verified account.</p><form className="application-form" onSubmit={submit}><div className="form-section"><h2>1. Applicant and business details</h2><div className="form-grid"><label>{franchise?"Legal applicant name":"Legal name"}<input required maxLength={180} value={form.legal_name} onChange={e=>setForm({...form,legal_name:e.target.value})}/></label>{franchise?<label>Proposed franchise name<input required maxLength={180} value={form.proposed_name} onChange={e=>setForm({...form,proposed_name:e.target.value})}/></label>:<label>Business / organization name<input maxLength={180} value={form.business_name} onChange={e=>setForm({...form,business_name:e.target.value})}/></label>}<label>Registration number (if applicable)<input maxLength={100} value={form.registration_number} onChange={e=>setForm({...form,registration_number:e.target.value})}/></label><label>Contact phone<input required maxLength={40} value={form.phone} onChange={e=>setForm({...form,phone:e.target.value})}/></label>{franchise&&<label>Contact person<input required maxLength={120} value={form.contact_name} onChange={e=>setForm({...form,contact_name:e.target.value})}/></label>}</div></div><div className="form-section"><h2>2. Location</h2><div className="form-grid"><label>Country<select required value={country} onChange={e=>setCountry(e.target.value)}><option value="">Select country</option>{countries.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></label><label>City<select required value={city} onChange={e=>setCity(e.target.value)} disabled={!country}><option value="">Select city</option>{cities.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></label><label className="full-field">Full business / operating address<textarea required maxLength={500} rows={3} value={form.address} onChange={e=>setForm({...form,address:e.target.value})}/></label></div></div>{!franchise&&<div className="form-section"><h2>3. Additional profile information</h2><div className="form-grid"><label>Website (optional)<input type="url" value={form.website} onChange={e=>setForm({...form,website:e.target.value})} placeholder="https://"/></label><label>Social profile URL (optional)<input type="url" value={form.social_url} onChange={e=>setForm({...form,social_url:e.target.value})} placeholder="https://"/></label>{slug==="rider"&&<label>Vehicle type<input maxLength={80} value={form.vehicle_type} onChange={e=>setForm({...form,vehicle_type:e.target.value})}/></label>}</div></div>}{franchise?<div className="form-section"><h2>3. Business plan</h2><label>Tell us about your proposed operation<textarea rows={5} maxLength={5000} value={form.business_plan} onChange={e=>setForm({...form,business_plan:e.target.value})}/></label></div>:<div className="form-section"><h2>4. Required documents</h2><p className="section-copy">PDF, JPG or PNG · Maximum 10 MB per document. Documents are stored privately for review.</p><div className="form-grid">{docs.map(doc=><label key={doc.key}>{doc.label}<input required type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" onChange={e=>setUploads({...uploads,[doc.key]:e.target.files?.[0]||null})}/>{uploads[doc.key]&&<small className="file-name">{uploads[doc.key]?.name}</small>}</label>)}</div></div>}{error&&<p className="form-error">{error}</p>}{message&&<p className="form-success">{message}</p>}<div className="form-submit-row"><button className="button" disabled={busy}>{busy?"Submitting application…":"Submit application"}</button><span>By submitting, you confirm the information is accurate.</span></div></form></section><footer className="footer"><span>© {new Date().getFullYear()} Yiwu Chacha International Trade Co., Ltd.</span><span>CHACHA · Partner verification</span></footer></main>;
}
