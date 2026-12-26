/**
 * Tunisian business vocabulary.
 *
 * Tunisian SMEs run their books in French, but the everyday spoken terms are
 * Arabic. Showing the French term with the Arabic one underneath is what makes
 * these screens readable to the person actually doing the work.
 *
 * The label follows the language of the screen; `fr` and `local` are shown as helper text.
 */

export interface TnLabel {
  en: string;
  fr: string;
  ar: string;
  /** The term used in conversation, transliterated. */
  local?: string;
}

export const INSTRUMENT_KIND: Record<string, TnLabel> = {
  cheque: { en: "Cheque", fr: "Chèque", local: "صك", ar: "صك" },
  traite: { en: "Commercial paper", fr: "Traite / Effet de commerce", local: "كمبيالة", ar: "كمبيالة" },
};

export const INSTRUMENT_STATUS: Record<string, TnLabel> = {
  draft: { en: "Draft", fr: "Brouillon", ar: "مسودة" },
  issued: { en: "Issued", fr: "Émis", ar: "صادر" },
  received: { en: "Received", fr: "Reçu", ar: "مستلم" },
  deposited: { en: "Deposited", fr: "Remis à l'encaissement", ar: "مودع للاستخلاص" },
  pending_clearance: { en: "Pending clearance", fr: "En cours d'encaissement", ar: "في طور الاستخلاص" },
  cleared: { en: "Cleared", fr: "Encaissé", ar: "مستخلص" },
  bounced: { en: "Bounced", fr: "Impayé / Sans provision", ar: "غير خالص" },
  cancelled: { en: "Cancelled", fr: "Annulé", ar: "ملغى" },
  settled: { en: "Settled", fr: "Régularisé", ar: "مسوى" },
  discounted: { en: "Discounted", fr: "Escompté", ar: "مخصوم" },
};

export const INSTALLMENT_STATUS: Record<string, TnLabel> = {
  pending: { en: "Pending", fr: "À échoir", ar: "لم يحن أجله" },
  partially_paid: { en: "Partly paid", fr: "Partiellement réglée", ar: "مدفوع جزئيا" },
  paid: { en: "Paid", fr: "Réglée", ar: "مدفوع" },
  overdue: { en: "Overdue", fr: "En retard", ar: "متأخر" },
  cancelled: { en: "Cancelled", fr: "Annulée", ar: "ملغى" },
};

export const PLAN_STATUS: Record<string, TnLabel> = {
  active: { en: "Active", fr: "En cours", ar: "جار" },
  completed: { en: "Completed", fr: "Soldé", ar: "خالص" },
  cancelled: { en: "Cancelled", fr: "Annulé", ar: "ملغى" },
  defaulted: { en: "Defaulted", fr: "En défaut", ar: "متعثر" },
};

export const PAYMENT_METHOD: Record<string, TnLabel> = {
  cash: { en: "Cash", fr: "Espèces", local: "Cash / كاش", ar: "نقدا" },
  bank_transfer: { en: "Bank transfer", fr: "Virement bancaire", ar: "تحويل بنكي" },
  cheque: { en: "Cheque", fr: "Chèque", ar: "صك" },
  traite: { en: "Commercial paper", fr: "Traite", local: "كمبيالة", ar: "كمبيالة" },
  card: { en: "Card", fr: "Carte bancaire", ar: "بطاقة بنكية" },
  bank_deposit: { en: "Cash deposit", fr: "Versement en banque", ar: "إيداع بنكي" },
  bank_withdrawal: { en: "Bank withdrawal", fr: "Retrait bancaire", ar: "سحب بنكي" },
};

export const BANK_TX_STATUS: Record<string, TnLabel> = {
  unmatched: { en: "Unmatched", fr: "Non rapproché", ar: "غير مطابق" },
  partially_matched: { en: "Partly matched", fr: "Partiellement rapproché", ar: "مطابق جزئيا" },
  matched: { en: "Matched", fr: "Rapproché", ar: "مطابق" },
  disputed: { en: "Disputed", fr: "En litige", ar: "محل نزاع" },
  ignored: { en: "Ignored", fr: "Ignoré", ar: "متجاهل" },
};

export const FISCAL_REGIME: Record<string, TnLabel> = {
  reel: { en: "Standard regime", fr: "Régime réel", ar: "النظام الحقيقي" },
  forfaitaire: { en: "Flat-rate regime", fr: "Régime forfaitaire", ar: "النظام التقديري" },
  export: { en: "Exporting company", fr: "Entreprise exportatrice", ar: "شركة مصدرة" },
  exempt: { en: "Exempt", fr: "Exonéré", ar: "معفى" },
};

/** Badge tone per status, reusing the design system's palette. */
export const STATUS_TONE: Record<string, string> = {
  draft: "employee",
  issued: "manager",
  received: "manager",
  deposited: "admin",
  pending_clearance: "admin",
  cleared: "green",
  bounced: "red",
  cancelled: "employee",
  settled: "green",
  discounted: "violet",
  pending: "employee",
  partially_paid: "manager",
  paid: "green",
  overdue: "red",
  active: "manager",
  completed: "green",
  defaulted: "red",
  unmatched: "employee",
  partially_matched: "manager",
  matched: "green",
  disputed: "red",
};

/** The term in the language of the screen. */
export function label(map: Record<string, TnLabel>, key: string): string {
  const lang = document.documentElement.lang;
  return map[key]?.[lang === "fr" || lang === "ar" ? lang : "en"] ?? key.replace(/_/g, " ");
}

/** "Émis" or "Traite / Effet de commerce · كمبيالة", for tooltips and hints. */
export function frLabel(map: Record<string, TnLabel>, key: string): string {
  const entry = map[key];
  if (!entry) return "";
  return entry.local ? `${entry.fr} · ${entry.local}` : entry.fr;
}

/** The same, without the currency: for columns and totals that already say it. */
export const amount = (n: string | number): string => formatTnd(n, "").trimEnd();

/** Format an amount the Tunisian way: 3 decimals, space thousands separator. */
export function formatTnd(value: string | number, currency = "TND", decimals = 3): string {
  const n = typeof value === "string" ? parseFloat(value) : value;
  if (Number.isNaN(n)) return "—";
  return `${n.toLocaleString("fr-TN", {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  })} ${currency}`;
}
