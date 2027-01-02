import { notFound } from "next/navigation";
import { getPortal, portals } from "@/lib/portals";

export function generateStaticParams() {
  return portals.map((portal) => ({ portal: portal.slug }));
}

export default async function PortalLandingPage({ params }: { params: Promise<{ portal: string }> }) {
  const { portal: slug } = await params;
  const portal = getPortal(slug);
  if (!portal) notFound();

  return (
    <main className="portal-shell" style={{"--portal-accent":portal.accent} as React.CSSProperties}>
      <header className="topbar"><a className="brand" href="/">CHACHA<small>{portal.eyebrow}</small></a><div className="top-actions"><a className="text-link" href="https://chachaprime.com">Marketplace</a><a className="button button-outline" href="#apply">Sign in / Apply</a></div></header>
      <section className="hero"><div className="hero-inner"><div className="eyebrow">{portal.eyebrow}</div><h1>{portal.headline}</h1><p className="hero-copy">{portal.description}</p><div className="hero-actions"><a className="button" href="#apply">Get started</a><a className="button button-outline" href="#how-it-works">How it works</a></div><div className="hero-note">{portal.subdomain}.chachaprime.com · Dedicated CHACHA workspace</div></div></section>
      <section className="content"><div className="eyebrow">YOUR WORKSPACE</div><h2 className="section-heading">Tools built around your role</h2><p className="section-copy">A focused experience designed to help you complete your work with clarity, accountability and the right level of access.</p><div className="cards">{portal.benefits.map((item,index)=><article className="info-card" key={item}><span className="number">0{index+1}</span><h3>{item}</h3><p>Available according to your approved account, role and permissions.</p></article>)}</div></section>
      <section className="content" id="how-it-works"><div className="eyebrow">ONBOARDING</div><h2 className="section-heading">Your next steps</h2><div className="steps">{portal.steps.map((step,index)=><article className="step" key={step}><span className="number">STEP 0{index+1}</span><strong>{step}</strong><p>Follow the guided process and keep your account information accurate.</p></article>)}</div></section>
      <section className="content"><div className="requirements"><div className="eyebrow">BEFORE YOU APPLY</div><h2 className="section-heading">What you may need</h2><p className="section-copy">Prepare the following information or documents for the relevant verification process.</p><ul>{portal.requirements.map((item)=><li key={item}>{item}</li>)}</ul></div></section>
      <section className="content" id="apply"><div className="cta"><div><h2>Ready to get started?</h2><p>Secure sign-in and the complete application workflow will connect to your CHACHA account and verification process.</p></div><a className="button" href={process.env.NEXT_PUBLIC_API_BASE_URL ? `${process.env.NEXT_PUBLIC_API_BASE_URL}/v1/auth/register` : "mailto:support@chachaprime.com"}>Continue to registration</a></div></section>
      <footer className="footer"><span>© {new Date().getFullYear()} Yiwu Chacha International Trade Co., Ltd.</span><span>CHACHA · {portal.name}</span></footer>
    </main>
  );
}
