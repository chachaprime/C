import { NextRequest, NextResponse } from "next/server";

const portalHosts = new Set([
  "admin","seller","rider","factory","supplier","distributor","franchise",
  "affiliate","pickup","influencer","warehouse","support","finance",
  "marketing","procurement","customer","b2b"
]);

export function middleware(request: NextRequest) {
  const hostname = (request.headers.get("host") || "").split(":")[0].toLowerCase();
  const parts = hostname.split(".");
  const subdomain = parts.length >= 3 ? parts[0] : "";
  if (!portalHosts.has(subdomain)) return NextResponse.next();

  const pathname = request.nextUrl.pathname;
  if (pathname.startsWith("/_next") || pathname.startsWith("/api") || pathname.includes(".") || ["/login","/register","/verify-email","/apply","/my-applications"].some(route => pathname === route || pathname.startsWith(route + "/"))) {
    return NextResponse.next();
  }

  const url = request.nextUrl.clone();
  url.pathname = `/${subdomain}${pathname === "/" ? "" : pathname}`;
  return NextResponse.rewrite(url);
}

export const config = {
  matcher: ["/((?!_next/static|_next/image|favicon.ico).*)"]
};
