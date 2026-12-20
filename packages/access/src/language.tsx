import { useEffect, useSyncExternalStore } from "react";
import { translations } from "./locales";

type Language = "en" | "my" | "th";
const key = "ace.language";
const event = "ace-language-change";

function subscribe(notify: () => void) {
  window.addEventListener(event, notify);
  window.addEventListener("storage", notify);
  return () => {
    window.removeEventListener(event, notify);
    window.removeEventListener("storage", notify);
  };
}

let preference: Language = "en";

function snapshot(): Language {
  try {
    const value = localStorage.getItem(key);
    return value === "my" || value === "th" ? value : "en";
  } catch {
    return preference;
  }
}

function setLanguage(language: Language) {
  preference = language;
  try {
    localStorage.setItem(key, language);
  } catch {
    // Use the in-memory selection when browser storage is unavailable.
  }
  window.dispatchEvent(new Event(event));
}

export function useLanguage() {
  const language = useSyncExternalStore(subscribe, snapshot, () => "en" as Language);
  function t(text: string, values?: Record<string, string | number>) {
    const label = text.trim().replace(/\s+/g, " ");
    const translated =
      language === "en" || !Object.hasOwn(translations, label)
        ? text
        : text.replace(text.trim(), translations[label][language === "my" ? 0 : 1]);
    return values
      ? translated.replace(/\{(\w+)\}/g, (token, key: string) =>
          Object.hasOwn(values, key) ? String(values[key]) : token,
        )
      : translated;
  }
  return { language, t };
}

export function LanguageSelect() {
  const { language, t } = useLanguage();
  useEffect(() => {
    document.documentElement.lang = language;
  }, [language]);

  return (
    <select
      className="ace-language"
      aria-label={t("Language")}
      value={language}
      onChange={(e) => setLanguage(e.target.value as Language)}
    >
      <option value="en" lang="en">
        English
      </option>
      <option value="my" lang="my">
        မြန်မာ
      </option>
      <option value="th" lang="th">
        ไทย
      </option>
    </select>
  );
}
