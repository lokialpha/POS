import type { MetadataRoute } from "next";

export default function manifest(): MetadataRoute.Manifest {
  return {
    name: "Ace POS",
    short_name: "POS",
    description: "Access your store and branches.",
    start_url: "/",
    display: "standalone",
    lang: "en",
    background_color: "#f9f7f0",
    theme_color: "#083f39",
    icons: [
      {
        src: "/icons/icon-192.png",
        sizes: "192x192",
        type: "image/png",
      },
      {
        src: "/icons/icon-512.png",
        sizes: "512x512",
        type: "image/png",
      },
    ],
  };
}
