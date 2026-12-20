import { useEffect, useRef, type FormEvent } from "react";
import { useLanguage } from "./language";

// Keep only a marker on the originating form. Successful resets and unmounts
// clear it, and two open invoice forms never clear each other's drafts.
export function trackDraft(event: FormEvent<HTMLFormElement>) {
  event.currentTarget.dataset.unsaved = "true";
}

export function clearDraft(form: HTMLFormElement) {
  delete form.dataset.unsaved;
}

export function useDraftGuard(cartOpen: boolean) {
  const root = useRef<HTMLElement>(null);
  const { t } = useLanguage();
  useEffect(() => {
    function beforeUnload(event: BeforeUnloadEvent) {
      if (cartOpen || root.current?.querySelector("form[data-unsaved]")) {
        event.preventDefault();
        event.returnValue = true;
      }
    }
    window.addEventListener("beforeunload", beforeUnload);
    return () => window.removeEventListener("beforeunload", beforeUnload);
  }, [cartOpen]);

  function canLeave(cartWarning?: string) {
    if (root.current?.querySelector("form[data-unsaved]")) {
      return confirm(t("Discard unsaved changes?"));
    }
    return !cartOpen || !cartWarning || confirm(t(cartWarning));
  }
  return { root, canLeave };
}
