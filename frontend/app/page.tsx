import Link from "next/link";
import { portals } from "@/lib/portals";

export default function HomePage() {
  return (
    <main className="portal-shell">
      <header className="topbar"><div className="brand">CHACHA<small>EVERYTHING YOU NEED, ALL IN ONE PLACE</small></div><div className="top-actions"><span className="text-link">Partner ecosystem</span></div></header>
      <section className="hero"><div className="hero-inner"><div className="eyebrow">CHACHA PARTNER ECOSYSTEM</div><h1>One connected network.<br/>Many ways to grow.</h1><p className="hero-copy">Choose the CHACHA workspace built for your role. From manufacturing and distribution to delivery, wholesale and customer services, each portal has a dedicated experience.</p><div className="hero-actions"><a className="button" href="#portals">Explore portals</a><a className="button button-outline" href="https://chachaprime.com">Visit marketplace</a></div><div className="hero-note">17 dedicated workspaces · One connected CHACHA ecosystem</div></div></section>
      <section className="content" id="portals"><div className="eyebrow">FIND YOUR WORKSPACE</div><h2 className="section-heading">Choose your CHACHA portal</h2><p className="section-copy">Each portal has its own purpose, onboarding requirements and role-based workspace.</p><div className="cards">{portals.map((portal,index)=><Link className="info-card" href={`https://${portal.subdomain}.chachaprime.com`} key={portal.slug}><span className="number">{String(index+1).padStart(2,"0")} / {portal.subdomain.toUpperCase()}</span><h3>{portal.name}</h3><p>{portal.description}</p></Link>)}</div></section>
      <footer className="footer"><span>© {new Date().getFullYear()} Yiwu Chacha International Trade Co., Ltd.</span><span>CHACHA · Everything You Need, All in One Place</span></footer>
    </main>
  );
}
