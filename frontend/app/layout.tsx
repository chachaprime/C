import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "CHACHA | Partner Portals",
  description: "CHACHA partner and operations portals.",
  applicationName: "CHACHA",
};

export default function RootLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return (
    <html lang="en">
      <body>{children}</body>
    </html>
  );
}
