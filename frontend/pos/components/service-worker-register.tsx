"use client";

import { useEffect } from "react";
import { getPosDatabase } from "@/lib/db";

export function ServiceWorkerRegister() {
  useEffect(() => {
    if (process.env.NODE_ENV !== "production") {
      return;
    }

    if (!("serviceWorker" in navigator)) {
      return;
    }

    navigator.serviceWorker.register("/sw.js").catch(() => {
      // The offline shell still renders if registration fails.
    });
  }, []);

  useEffect(() => {
    try {
      getPosDatabase();
    } catch {
      // IndexedDB is unavailable during server rendering.
    }
  }, []);

  return null;
}
