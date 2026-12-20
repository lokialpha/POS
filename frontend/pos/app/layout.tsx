import type { ReactNode } from "react";
import type { Metadata, Viewport } from "next";
import { ServiceWorkerRegister } from "@/components/service-worker-register";
import "./globals.css";
import "@pos/access/style.css";

export const viewport: Viewport = { themeColor: "#083f39" };

export const metadata: Metadata = {
  icons: { icon: "/lotus.svg" },
  title: "Ace POS",
  description: "Sign in to your store and view branches.",
};

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="en" className="h-full antialiased">
      <body className="min-h-full flex flex-col">
        <ServiceWorkerRegister />
        {children}
      </body>
    </html>
  );
}
