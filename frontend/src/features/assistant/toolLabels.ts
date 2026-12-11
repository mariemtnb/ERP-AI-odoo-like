/**
 * Plain-language labels for the steps the assistant takes, shown while it
 * works ("Analysing profit…") instead of raw tool names.
 */
import { TITLES, type Lang } from "./approval";

const READ: Record<string, Record<Lang, string>> = {
  search_product: { fr: "Recherche de produits", en: "Searching products", ar: "البحث عن المنتجات" },
  get_low_stock_products: { fr: "Contrôle des stocks bas", en: "Checking low stock", ar: "فحص المخزون المنخفض" },
  search_customer: { fr: "Recherche de clients", en: "Searching customers", ar: "البحث عن الحرفاء" },
  search_supplier: { fr: "Recherche de fournisseurs", en: "Searching suppliers", ar: "البحث عن المزوّدين" },
  get_customer_history: { fr: "Historique du client", en: "Customer history", ar: "سجل الحريف" },
  get_dashboard_statistics: { fr: "Indicateurs du tableau de bord", en: "Dashboard figures", ar: "مؤشرات لوحة القيادة" },
  get_sales_report: { fr: "Rapport des ventes", en: "Sales report", ar: "تقرير المبيعات" },
  get_sales_forecast: { fr: "Prévision des ventes", en: "Sales forecast", ar: "توقع المبيعات" },
  get_warehouse_stock: { fr: "Stock par entrepôt", en: "Stock by warehouse", ar: "المخزون حسب المستودع" },
  search_leads: { fr: "Recherche de prospects", en: "Searching leads", ar: "البحث عن الفرص" },
  get_trial_balance: { fr: "Balance comptable", en: "Trial balance", ar: "ميزان المراجعة" },
  get_income_statement: { fr: "Compte de résultat", en: "Income statement", ar: "قائمة الدخل" },
  list_journal_entries: { fr: "Écritures comptables", en: "Journal entries", ar: "القيود المحاسبية" },
  list_outstanding_instruments: { fr: "Chèques et traites en cours", en: "Outstanding cheques", ar: "الشيكات والكمبيالات الجارية" },
  get_instrument: { fr: "Détail d'un chèque", en: "Cheque details", ar: "تفاصيل الشيك" },
  get_instrument_summary: { fr: "Synthèse des chèques", en: "Cheque summary", ar: "ملخص الشيكات" },
  list_bounced_instruments: { fr: "Chèques impayés", en: "Bounced cheques", ar: "الشيكات بدون رصيد" },
  list_overdue_installments: { fr: "Échéances en retard", en: "Overdue instalments", ar: "الأقساط المتأخرة" },
  list_installment_plans: { fr: "Échéanciers", en: "Instalment plans", ar: "خطط التقسيط" },
  get_customer_credit: { fr: "Encours client", en: "Customer credit", ar: "رصيد الحريف" },
  list_unreconciled_bank_transactions: { fr: "Opérations bancaires à rapprocher", en: "Unreconciled bank lines", ar: "العمليات البنكية غير المسوّاة" },
  suggest_bank_match: { fr: "Recherche de correspondances", en: "Finding matches", ar: "البحث عن تطابق" },
  get_reconciliation_report: { fr: "Rapport de rapprochement", en: "Reconciliation report", ar: "تقرير التسوية" },
  list_bank_accounts: { fr: "Comptes bancaires", en: "Bank accounts", ar: "الحسابات البنكية" },
  explain_journal_entry: { fr: "Explication d'une écriture", en: "Explaining an entry", ar: "شرح قيد" },
  get_localization_settings: { fr: "Paramètres fiscaux", en: "Tax settings", ar: "الإعدادات الجبائية" },
  get_profit_summary: { fr: "Analyse des bénéfices", en: "Analysing profit", ar: "تحليل الأرباح" },
  get_best_products: { fr: "Produits les plus rentables", en: "Most profitable products", ar: "المنتجات الأكثر ربحًا" },
  search_documents: { fr: "Recherche documentaire", en: "Searching documents", ar: "البحث في الوثائق" },
  get_stock_report: { fr: "Rapport de stock", en: "Stock report", ar: "تقرير المخزون" },
  list_recent_sales: { fr: "Dernières ventes", en: "Recent sales", ar: "آخر المبيعات" },
};

export function toolLabel(name: string, lang: Lang): string {
  return READ[name]?.[lang] ?? TITLES[name]?.[lang] ?? name.replace(/_/g, " ");
}
