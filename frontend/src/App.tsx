import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { BrowserRouter, Route, Routes } from "react-router-dom";
import Layout from "@/components/Layout";
import { ThemeProvider } from "@/lib/theme";
import { HelpLayer } from "@/components/HelpLayer";
import { I18nProvider } from "@/lib/i18n";
import { SessionProvider } from "@/lib/session";
import { AuthProvider } from "@/features/auth/AuthContext";
import LoginPage from "@/features/auth/LoginPage";
import SignupPage from "@/features/auth/SignupPage";
import ForgotPasswordPage from "@/features/auth/ForgotPasswordPage";
import ResetPasswordPage from "@/features/auth/ResetPasswordPage";
import ProfilePage from "@/features/settings/ProfilePage";
import { ProtectedRoute } from "@/features/auth/ProtectedRoute";
import AccountingPage from "@/features/accounting/AccountingPage";
import AdministrationPage from "@/features/admin/AdministrationPage";
import BankingPage from "@/features/treasury/BankingPage";
import InstallmentsPage from "@/features/treasury/InstallmentsPage";
import InstrumentsPage from "@/features/treasury/InstrumentsPage";
import LocalizationPage from "@/features/settings/LocalizationPage";
import ReconciliationPage from "@/features/treasury/ReconciliationPage";
import OwnerProfitPage from "@/features/owner/OwnerProfitPage";
import PayrollPage from "@/features/payroll/PayrollPage";
import LabourLawPage from "@/features/hr/LabourLawPage";
import InventoryPage from "@/features/inventory/InventoryPage";
import AssistantPage from "@/features/assistant/AssistantPage";
import CrmPage from "@/features/crm/CrmPage";
import PosPage from "@/features/pos/PosPage";
import PosRegisterPage from "@/features/pos/PosRegisterPage";
import ReturnsPage from "@/features/returns/ReturnsPage";
import LotsPage from "@/features/lots/LotsPage";
import ReorderPage from "@/features/reorder/ReorderPage";
import CurrencyPage from "@/features/currency/CurrencyPage";
import HrPage from "@/features/hr/HrPage";
import AssetsPage from "@/features/assets/AssetsPage";
import RemarksPage from "@/features/remarks/RemarksPage";
import PurchaseRequestsPage from "@/features/purchaserequests/PurchaseRequestsPage";
import SupplierReturnsPage from "@/features/supplierreturns/SupplierReturnsPage";
import SupplyChainPage from "@/features/supplychain/SupplyChainPage";
import KpiPage from "@/features/activity/KpiPage";
import ManufacturingPage from "@/features/manufacturing/ManufacturingPage";
import ProjectsPage from "@/features/projects/ProjectsPage";
import RfqPage from "@/features/procurement/RfqPage";
import HelpdeskPage from "@/features/helpdesk/HelpdeskPage";
import SubscriptionsPage from "@/features/subscriptions/SubscriptionsPage";
import MarketingPage from "@/features/marketing/MarketingPage";
import ShippingPage from "@/features/shipping/ShippingPage";
import BiPage from "@/features/bi/BiPage";
import DashboardPage from "@/features/dashboard/DashboardPage";
import LandingPage from "@/features/landing/LandingPage";
import DocumentsPage from "@/features/documents/DocumentsPage";
import ReportsPage from "@/features/reports/ReportsPage";
import PartnersPage from "@/features/partners/PartnersPage";
import ProductsPage from "@/features/products/ProductsPage";
import UsersPage from "@/features/users/UsersPage";
import RolesPage from "@/features/roles/RolesPage";
import PricelistsPage from "@/features/pricelists/PricelistsPage";
import ImportsPage from "@/features/imports/ImportsPage";
import ScanPage from "@/features/scans/ScanPage";
import VendorBillsPage from "@/features/vendorbills/VendorBillsPage";
import VatReturnPage from "@/features/reports/VatReturnPage";
import WithholdingPage from "@/features/withholding/WithholdingPage";
import DeclarationsPage from "@/features/declarations/DeclarationsPage";
import FiscalCalendarPage from "@/features/fiscal/FiscalCalendarPage";
import CorporateTaxPage from "@/features/corporatetax/CorporateTaxPage";
import PayrollDeclarationsPage from "@/features/payrolldecl/PayrollDeclarationsPage";
import CollectionsPage from "@/features/collections/CollectionsPage";
import LoansPage from "@/features/loans/LoansPage";
import BudgetsPage from "@/features/budgets/BudgetsPage";
import DeferralsPage from "@/features/deferrals/DeferralsPage";
import StatementsPage from "@/features/statements/StatementsPage";
import YearEndPage from "@/features/statements/YearEndPage";
import EInvoicesPage from "@/features/einvoices/EInvoicesPage";
import TejPage from "@/features/tej/TejPage";
import CashPaymentsPage from "@/features/cash/CashPaymentsPage";
import StockCountPage from "@/features/inventory/StockCountPage";
import MaintenancePage from "@/features/maintenance/MaintenancePage";
import StockTasksPage from "@/features/inventory/StockTasksPage";
import PortalSalePage from "@/features/portal/PortalSalePage";
import PortalPayPage from "@/features/portal/PortalPayPage";

// Keep results warm across tab switches: the dev backend re-bootstraps Laravel
// on every request, so refetching all of a page's queries on each navigation is
// what makes tabs feel slow. Serve cached data instantly, refetch in the
// background, and don't refetch just because the window regained focus.
const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      gcTime: 5 * 60_000,
      refetchOnWindowFocus: false,
      retry: 1,
    },
  },
});

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <ThemeProvider>
      <I18nProvider>
      <HelpLayer />
      <AuthProvider>
        {/* Effective permissions + enabled modules, so the shell can hide
            what this user cannot reach. The backend still enforces both. */}
        <SessionProvider>
        <BrowserRouter>
          <Routes>
            <Route path="/welcome" element={<LandingPage />} />
            <Route path="/login" element={<LoginPage />} />
            <Route path="/signup" element={<SignupPage />} />
            <Route path="/forgot-password" element={<ForgotPasswordPage />} />
            <Route path="/reset-password" element={<ResetPasswordPage />} />
            <Route path="/portal/sales/:token" element={<PortalSalePage />} />
            <Route path="/portal/pay/:token" element={<PortalPayPage />} />
            <Route element={<ProtectedRoute />}>
              <Route element={<Layout />}>
                <Route index element={<DashboardPage />} />
                <Route path="settings/profile" element={<ProfilePage />} />
                <Route element={<ProtectedRoute roles={["admin", "manager"]} />}>
                  <Route path="reports" element={<ReportsPage />} />
                  <Route path="reports/vat" element={<VatReturnPage />} />
                  <Route path="withholdings" element={<WithholdingPage />} />
                  <Route path="declarations" element={<DeclarationsPage />} />
                  <Route path="fiscal-calendar" element={<FiscalCalendarPage />} />
                  <Route path="corporate-tax" element={<CorporateTaxPage />} />
                  <Route path="payroll-declarations" element={<PayrollDeclarationsPage />} />
                  <Route path="collections" element={<CollectionsPage />} />
                  <Route path="loans" element={<LoansPage />} />
                  <Route path="budgets" element={<BudgetsPage />} />
                  <Route path="deferrals" element={<DeferralsPage />} />
                  <Route path="statements" element={<StatementsPage />} />
                  <Route path="year-end" element={<YearEndPage />} />
                  <Route path="einvoices" element={<EInvoicesPage />} />
                  <Route path="tej" element={<TejPage />} />
                  <Route path="pos-register" element={<PosRegisterPage />} />
                  <Route path="cash-payments" element={<CashPaymentsPage />} />
                  <Route path="report-builder" element={<BiPage />} />
                  <Route path="accounting" element={<AccountingPage />} />
                  <Route path="instruments" element={<InstrumentsPage />} />
                  <Route path="installments" element={<InstallmentsPage />} />
                  <Route path="banking" element={<BankingPage />} />
                  <Route path="reconciliation" element={<ReconciliationPage />} />
                  <Route path="scan" element={<ScanPage />} />
                  <Route path="owner" element={<OwnerProfitPage />} />
                  <Route path="subscriptions" element={<SubscriptionsPage />} />
                  <Route path="marketing" element={<MarketingPage />} />
                  <Route path="payroll" element={<PayrollPage />} />
                  <Route path="labour-law" element={<LabourLawPage />} />
                  <Route path="hr" element={<HrPage />} />
                  <Route path="assets" element={<AssetsPage />} />
                  <Route path="returns" element={<ReturnsPage />} />
                  <Route path="lots" element={<LotsPage />} />
                  <Route path="stock-counts" element={<StockCountPage />} />
                  <Route path="reordering" element={<ReorderPage />} />
                  <Route path="rfqs" element={<RfqPage />} />
                  <Route path="supplier-returns" element={<SupplierReturnsPage />} />
                  <Route path="supply-chain" element={<SupplyChainPage />} />
                  <Route path="kpi" element={<KpiPage />} />
                </Route>
                <Route path="products" element={<ProductsPage />} />
                <Route path="remarks" element={<RemarksPage />} />
                <Route path="purchase-requests" element={<PurchaseRequestsPage />} />
                <Route path="inventory" element={<InventoryPage />} />
                <Route path="maintenance" element={<MaintenancePage />} />
                <Route path="stock-tasks" element={<StockTasksPage />} />
                <Route
                  path="customers"
                  element={<PartnersPage kind="customers" title="Customers" />}
                />
                <Route
                  path="suppliers"
                  element={<PartnersPage kind="suppliers" title="Suppliers" />}
                />
                <Route
                  path="purchases"
                  element={<DocumentsPage kind="purchases" title="Purchases" />}
                />
                <Route element={<ProtectedRoute roles={["admin", "manager"]} />}>
                  <Route path="import-files" element={<ImportsPage />} />
                  <Route path="vendor-bills" element={<VendorBillsPage />} />
                </Route>
                <Route
                  path="sales"
                  element={<DocumentsPage kind="sales" title="Sales" />}
                />
                <Route path="pos" element={<PosPage />} />
                <Route element={<ProtectedRoute roles={["admin", "manager"]} />}>
                  <Route path="pricelists" element={<PricelistsPage />} />
                </Route>
                <Route element={<ProtectedRoute roles={["admin", "manager"]} />}>
                  <Route path="manufacturing" element={<ManufacturingPage />} />
                </Route>
                <Route path="crm" element={<CrmPage />} />
                <Route path="projects" element={<ProjectsPage />} />
                <Route path="helpdesk" element={<HelpdeskPage />} />
                <Route path="shipping" element={<ShippingPage />} />
                <Route path="assistant" element={<AssistantPage />} />
                <Route element={<ProtectedRoute roles={["admin"]} />}>
                  <Route path="users" element={<UsersPage />} />
                  <Route path="settings/localization" element={<LocalizationPage />} />
                  <Route path="settings/currencies" element={<CurrencyPage />} />
                  <Route path="settings/administration" element={<AdministrationPage />} />
                </Route>
                <Route element={<ProtectedRoute roles={["super_admin"]} />}>
                  <Route path="settings/roles" element={<RolesPage />} />
                </Route>
              </Route>
            </Route>
          </Routes>
        </BrowserRouter>
        </SessionProvider>
      </AuthProvider>
      </I18nProvider>
      </ThemeProvider>
    </QueryClientProvider>
  );
}
