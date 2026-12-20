import type { ReactNode } from "react";
import type { Metadata, Viewport } from "next";
import "./globals.css";
import "@pos/access/style.css";

export const viewport: Viewport = { themeColor: "#083f39" };

export const metadata: Metadata = {
  icons: { icon: "/lotus.svg" },
  title: "Ace POS · Console",
  description: "Manage access to your Ace POS stores.",
};

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="en" className="h-full antialiased">
      <body className="min-h-full flex flex-col">{children}</body>
    </html>
  );
}
