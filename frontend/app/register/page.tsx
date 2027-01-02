"use client";
import { FormEvent, useState } from "react";
import Link from "next/link";
import { apiRequest, saveSession } from "@/lib/api";

export default function RegisterPage() {
  const [form,setForm]=useState({name:"",email:"",password:"",password_confirmation:""});
  const [message,setMessage]=useState(""); const [error,setError]=useState(""); const [busy,setBusy]=useState(false);
  async function submit(event:FormEvent){event.preventDefault();setBusy(true);setError("");setMessage("");try{const result=await apiRequest<{message:string}>("/auth/register",{method:"POST",body:JSON.stringify(form)});setMessage(result.message+" Please verify your email using the code we sent.");sessionStorage.setItem("chacha_verify_email",form.email);window.location.href="/verify-email";}catch(e){setError(e instanceof Error?e.message:"Registration failed");}finally{setBusy(false);}}
  return <main className="auth-wrap"><section className="auth-card"><Link className="brand" href="/">CHACHA<small>PARTNER ECOSYSTEM</small></Link><div className="eyebrow">CREATE YOUR ACCOUNT</div><h1 className="section-heading">Start with CHACHA</h1><p className="section-copy">Create one account, verify your email, then continue to the portal application.</p><form className="auth-form" onSubmit={submit}><label>Full name<input required maxLength={120} value={form.name} onChange={e=>setForm({...form,name:e.target.value})}/></label><label>Email address<input required type="email" value={form.email} onChange={e=>setForm({...form,email:e.target.value})}/></label><label>Password<input required minLength={8} type="password" value={form.password} onChange={e=>setForm({...form,password:e.target.value})}/></label><label>Confirm password<input required minLength={8} type="password" value={form.password_confirmation} onChange={e=>setForm({...form,password_confirmation:e.target.value})}/></label>{error&&<p className="form-error">{error}</p>}{message&&<p className="form-success">{message}</p>}<button className="button auth-submit" disabled={busy}>{busy?"Creating account…":"Create account"}</button></form><p className="auth-foot">Already registered? <Link href="/login">Sign in</Link></p></section></main>;
}
