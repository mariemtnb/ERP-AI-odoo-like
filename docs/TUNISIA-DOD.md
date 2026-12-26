# Tunisian accounting & credit — Definition of Done list

What is missing from Intelligent ERP v1.4 to cover Tunisian accounting, tax
filings with the recette des finances (القباضة المالية), and credit management.
Items are done **one at a time, in this order**. An item is ticked only when
every point of its DoD is true.

**Common DoD for every item**
- Rates, thresholds and due dates are **settings** (finance law changes), never hardcoded.
- Backend feature tests cover the rules, including edge cases; the whole suite passes.
- The screen exists in the UI, in FR / EN / AR, with role checks (managers/admins).
- Every money movement posts a balanced journal entry through `account_mappings`.
- Changes appear in the audit trail.
- Official forms are reproduced or auto-filled from the data. Nobody retypes figures.
- Figures to confirm with a chartered accountant are listed in the item's notes.

---

## 1. TVA report: correct figures  ✅ done
- [x] Output TVA includes **POS sales** (paid tickets), each line at its own rate.
- [x] Output TVA is reduced by **credit notes (avoirs)**, at the rate of the original sale line.
- [x] Input TVA comes from **vendor bills** (the legal basis), not from purchase orders.
- [x] Bills still in *exception* are excluded and shown as "pending", not silently dropped.
- [x] Goods received but **not yet billed** are shown for information (not deductible).
- [x] **Crédit de TVA reporté**: the credit left from earlier months is computed automatically and can be overridden by the figure from the last filed declaration.
- [x] POS, credit note and vendor bill lines store their TVA rate (`tax_rate`); existing rows are backfilled.
- [x] Screen shows each block (sales, POS, avoirs, bills, credit carried) and the rate breakdown.
- [x] Tests: POS, avoirs, bills, exception bills, carried credit, override.

## 2. Timbre fiscal and retenue à la source  ✅ done
- [x] Timbre fiscal added to every customer invoice when enabled (flat amount, or a scale by invoice amount — LF 2026 large-store brackets), shown on the PDF, posted to the stamp account (4458), not to revenue. Customers can be exempt. POS tickets carry none.
- [x] Retenue à la source on supplier payments: editable rate table (purchases ≥ 1 000 TND TTC 1.5 %, honoraires réel 3 %, forfaitaire 10 %, loyers 10 %, hôtels 5 %), threshold checked on the invoice total; default type per supplier.
- [x] Payment posts: supplier for the gross, treasury for the net, *État — retenues à reverser* (4322) for the withheld part.
- [x] Printable **certificat de retenue** (RS-YYYY-NNNN) per payment, laid out like the official model (payer / retenues / bénéficiaire).
- [x] Customer side: retenue suffered recorded with the customer's certificate number, posted as a receivable from the State (4341).
- [x] Yearly listing of all retenues (by month, by supplier/customer, detail) with CSV export, ready for the déclaration de l'employeur.
- [x] Also: matricule fiscal on customers and suppliers; supplier bills can be paid (marked paid once covered); the invoice PDF shows the company's fiscal identity, HT / TVA by rate / TTC / timbre.

## 3. Déclaration mensuelle (الدكلاراسيون الشهرية)  ✅ done
- [x] One declaration per month, built from the data, section by section as on the DGI form (imprimé 2023, downloaded from finances.gov.tn): retenues à la source (payroll IRPP line 1, CSS line 3, supplier payments on the line of their retenue type), TFP, FOPROLOS, TVA (CA HT by rate, deductible purchases, avoirs as *déduction complémentaire*, crédit reporté), FODEC, droit de timbre (number of invoices), TCL, summary.
- [x] Lifecycle: draft (recompute, manual droit de consommation and pénalités) → locked → filed (date, e-filing reference) → paid (recette des finances, code, **quittance** number, date) + scan of the quittance.
- [x] Locked periods: sales, POS, avoirs, supplier bills and payments with a retenue dated inside a declared month are refused; only an admin can reopen a locked (not yet filed) month. Corrections go in a later month.
- [x] Payment posts Dr retenues à reverser (4322) / IRPP-CSS (4321) / TVA (4367) / timbre (4458) / taxes (66: TFP, FOPROLOS, TCL, FODEC, consumption) / pénalités (6711) — Cr bank or cash.
- [x] The crédit de TVA of a declared month feeds the TVA report (item 1) of the following months.
- [x] The declaration is printed filled in (PDF), laid out like the official form, ready to copy to the form or the télédéclaration.
- [x] Due date = 28th of the following month (setting); undeclared or late months flagged.

Notes / limits
- The official PDF has no fillable fields: the ERP prints its own copy with the same sections and line numbers rather than writing on top of the DGI file.
- Droit de consommation and pénalités are typed in (no per-product excise data yet; penalty estimation is item 4).
- TVA retenue à la source suffered from public customers (25 %) is now its own line (item 15).
- TVA is paid from 4367, but sales still post TVA inside revenue (item 9): until then 4367 shows the payments only.
- [x] Retenues and certificates exported in the format of the TEJ platform (tej.finances.gov.tn) — done in item 12.

## 4. Scheduler worker and fiscal calendar  ✅ done
- [x] A `scheduler` container (dev and prod compose files) runs `schedule:work`; `notifications:scan` runs hourly and also refreshes overdue installments.
- [x] Fiscal calendar page: monthly declaration (tracked by its declaration), acomptes provisionnels 28/06-09-12, CNSS quarterly (15th after the quarter), annual IS 25/03, déclaration de l'employeur 28/02 — editable rules (months, day, alert window, active) in Localisation → Échéances; weekend deadlines move to Monday; other obligations are marked done with date, amount and quittance.
- [x] Alerts N days before each deadline and when it is missed (one per deadline, managers and admins). Deadlines that predate the calendar are listed but not alerted.
- [x] Late penalties estimated (art. 81 CDPF as applied in 2026: 1.25 % per month or fraction, + 3 % after 60 days, capped at the tax — rates in settings) on the calendar and on a late declaration, with a button to put the estimate in the declaration.
- [x] Attestation de situation fiscale (and CNSS / others): number, dates, scan; alert before expiry and when expired.

Notes / limits
- Public holidays are not known (only weekends move a deadline).
- Penalty rates and some dates differ between published sources (employer declaration 28/02 vs 30/04, e-filers' monthly day 20 vs 28): all are settings; confirm with the accountant.
- Acomptes and CNSS amounts are typed in when marking them done; computing the acomptes is item 5, CNSS declarations item 6.

## 5. Impôt sur les sociétés and acomptes provisionnels (القسط الاحتياطي)  ✅ done
- [x] **Prerequisite — TVA out of the books' revenue and stock** (pulled forward from item 9): sales, POS and credit notes post revenue HT and TVA to 4367; goods receipts post stock HT and TVA to 4366; average stock cost is HT. The dashboard revenue is HT too (TTC kept alongside).
- [x] TVA liquidation posted when a monthly declaration is locked (Dr 4367 / Cr 4366 / Cr 4369 TVA à payer), reversed if reopened; its payment clears 4369.
- [x] IS computation: accounting result (ledger, calendar year) + add-backs (IS/CSS and tax penalties automatically, others typed) − deductions = fiscal result → taxable profit rounded down to the dinar → IS at the configured rate (20 % in 2026), **minimum d'impôt** (0.2 % of local turnover TTC, floor 500), **CSS** (3 %, minimum 400).
- [x] Three acomptes provisionnels per year, each 30 % of last year's tax due (from the locked return, or typed for the first year), due on the calendar's June/September/December deadlines; customer retenues can be imputed on them; payment posts Dr 4342 / Cr bank or cash and ticks the calendar.
- [x] Annual liquidation: tax due − acomptes paid − retenues suffered = balance to pay (+ CSS) or excess carried; lock books the tax (Dr 69 / Cr 434), settlement imputes 4342 and 4341 and pays the rest; ticks the calendar.
- [x] Liquidation statement PDF (détermination du résultat fiscal, calcul de l'impôt, liquidation).

Notes / limits
- Fiscal year = calendar year.
- Entries posted before this change are still TTC (revenue and stock); only new entries are HT.
- Deductible TVA is booked at goods receipt; the declaration uses supplier bills — timing differences stay on 4366.
- The official annual return form (with its annexes) is not reproduced: the PDF is the liquidation to copy onto it. Rates follow LF 2025/2026 as published (IS 20 %); confirm with the accountant, especially the purchases retenue line that the 2023 form ties to "IS at 15 %".

## 6. Payroll declarations  ✅ done
- [x] Employer charges booked when a pay run is approved: CNSS employer share (Dr 647 / Cr 4311 — was computed but never posted), TFP and FOPROLOS (Dr 66 / Cr 4325); the monthly declaration's payment now clears 4325. Totals shown on the run.
- [x] CNSS quarterly declaration: salaries per employee and month from approved runs, employee and employer shares, due date from the calendar; draft → filed → paid (Dr 4311 / Cr bank), ticks the calendar.
- [x] CNSS télédéclaration file built to the official CNSS layout (Desc_File_cnss.pdf, downloaded from services.cnss.tn): 80 characters per employee, salary in millimes, 12 lines per page, CR LF.
- [x] Yearly certificat de retenue IRPP per employee (PDF).
- [x] Déclaration de l'employeur built to the DGI cahier des charges 2022-2023 (EMPCCA_22-23.pdf, downloaded from finances.gov.tn): DECEMP_YY (49 records × 38), ANXEMP_1_YY_1 (salaries) and ANXEMP_2_YY_1 (fees, commissions, rents), zipped; supplier retenues land on their summary line (honoraires 9, loyers 4/5, hôtels 11, acquisitions 29/30/32).
- [x] Employees get CIN / carte de séjour, CNSS number, family status and address; the employee form can now edit existing employees.

Notes / limits
- Annex record length: the layouts end at position 399 while the rules text says 405; lines are padded with spaces to 405 (one constant, `EmployerDeclarationService::ANNEX_RECORD_LENGTH`). Check with the DGI validator before the first real filing.
- Annexes III–VII (capital income, board fees, non-residents…) are declared "not filed": the ERP has no such data.
- Physical vs legal person for annex II is read from the supplier's matricule fiscal category (M = personne morale).
- Pay runs approved before this change have no employer-charge entry.

## 7. Customer credit control  ✅ done
- [x] Open items per customer (invoices after their payment terms, installments, late-interest notes; payments, online payments and cheques applied to their invoice or the oldest first; a bounced cheque re-opens what it paid).
- [x] Credit limit, manual hold and own payment terms per customer. Confirming a sale is refused when the customer is on hold, doubtful, has arrears past the grace period, or would exceed the limit (exposure includes uncleared cheques); a manager/admin can override with a reason, recorded on the sale.
- [x] Late interest on overdue installments (annual rate and grace in settings, 0 = off): billed as a note de débit (ND-…) that adds an installment to the plan, posted Dr customer / Cr 7631; never charged twice for the same days.
- [x] Relances in 3 levels (days overdue in settings, repeat window): email with the letter attached, SMS through a configurable HTTP gateway, printable letter (rappel, 2e rappel, mise en demeure); managers are alerted when one is due.
- [x] Aged balance (balance âgée): not due, 1–30, 31–60, 61–90, > 90 days, per customer, with a drill-down.
- [x] Doubtful customers: balance moved to 416, provision (Dr 6817 / Cr 491), adjustable; payments then clear 416; write-off Dr 654 / Cr 416 releases the provision (Dr 491 / Cr 7817).
- [x] Bounced cheque follow-up (Loi 2024-41): bank notice → CNP expected after 7 working days → CNP → complaint → regularisation deadline (9 months), with alerts when the CNP is late or the deadline is near/passed.

Notes / limits
- No Tunisian source confirmed a legal late-interest rate or the tax rules for provisions: late interest is off by default and the provision % is chosen per customer — confirm with the accountant. Late interest is billed without TVA.
- TVA on written-off debts is not regularised automatically.
- SMS needs a gateway account; the URL is a setting.

## 8. Bank credit: loans, leasing, discounting  ✅ done
- [x] Loans (emprunts): amount, annual rate, number of instalments, frequency (monthly / quarterly / half-yearly / yearly), method (constant instalments or constant principal), deferral (interest only) → amortization schedule with live preview; disbursement Dr bank / Cr 164; each instalment, paid in order, posts Dr 164 principal + Dr 6511 interest / Cr bank; the loan closes when repaid.
- [x] Leasing contracts: same schedule plus residual value (purchase option, its own last line) and TVA on rents; start posts Dr 2283 / Cr 1675 and creates the fixed asset to depreciate; each rent posts principal (1675), interest (6511), TVA deductible (4366).
- [x] Escompte des traites: an incoming traite is handed to the bank (interest, commission, TVA on commission): Dr bank net + agios / Cr 5114 effets escomptés non échus; at maturity paid → Dr 5114 / Cr 413; unpaid → the bank takes it back (Dr 5114 / Cr bank) and the customer owes it again; listed on the page while not yet due; counted in the customer's exposure.
- [x] Alerts for instalments due within 7 days or missed.

Notes / limits
- Periodic rate = annual rate ÷ periods per year (proportional); banks quoting an actuarial rate will differ slightly — the schedule can be adjusted while in draft.
- No early repayment or rate renegotiation yet (create a new contract).
- Leasing follows NCT 41 (lessee capitalises the asset); the depreciation itself runs in the fixed-assets module.

## 9. Financial statements (SCF / NCT) ✅
- [x] Bilan (balance sheet) in the NCT 01 model: actifs non courants / courants, capitaux propres, passifs non courants / courants. Accounts are classified by their Tunisian code; third-party accounts (40–48, and the legacy 1100 / 2000) go to assets or liabilities by the sign of their balance. Shows "Équilibré" or the gap. PDF.
- [x] État des flux de trésorerie, indirect method (modèle autorisé): exploitation, investissement, financement; reconciles to the change in cash (liquidités net of concours bancaires). PDF.
- [x] Grand livre (opening balance, running balance, lettering code; by account and/or partner) and journals (by journal code, with totals). PDF and CSV (`;`, UTF-8).
- [x] Lettrage: ledger lines on third-party accounts now carry their customer or supplier (existing lines back-filled by the migration). Manual matching of lines that sum to zero, automatic matching (whole partner when it nets to zero, else exact debit/credit pairs), codes A, B… AA, unmatching.
- [x] Year-end closing: closing a fiscal year (Administration or the Clôture tab) posts income and expenses to 13 Résultat de l'exercice in journal CL dated the last day; posting into a closed year is now refused (the README promised it, nothing enforced it). Reopening reverses the closing entry. After the AGO, the result is allocated: 11 réserves, 457 dividendes, rest to 12 report à nouveau (a loss goes to 12).
- [x] Sales, POS, avoirs, receipts and payments resolve accounts through `account_mappings` (no more fixed 1100 / 4000 codes).
- [x] Depreciation reaches the ledger (Dr 6811 / Cr 282, dated month end) for assets booked through the new "Réglée par" choice (bank or supplier) or capitalised from a leasing contract. Older assets keep depreciating off-ledger, as before.
- [x] Sales post TVA collectée (4367) and purchases TVA déductible (4366) separately instead of inside revenue / stock (done with item 5).
- Limits:
  - Entries posted before item 5 are TTC, so 2026 demo figures still carry some TVA inside revenue and stock.
  - The demo data has cheques and traites received with no sale ever posted, so 1100 is in credit and appears as "Autres passifs courants".
  - No état de résultat in the full NCT layout yet (the existing income statement is used); no notes aux états financiers.
  - Fiscal year = calendar year (from item 5).

## 10. El Fatoora (TTN e-invoicing) ✅
- [x] Invoices (I-11) and credit notes (I-12, referring to the invoice) exported in TEIF, checked against TTN's own schema 1.8.9 (copied unmodified; its XSD 1.1 rules are checked in PHP).
- [x] Signed in TTN's format (enveloped XAdES-B, RSA-SHA256, policy 2.16.788.1.2.1.3) with a .p12 certificate on the server, or signed elsewhere (USB key, DigiGo, Mobile ID) and imported back after checking the content is unchanged.
- [x] Sent with TTN's web service (saveEfact), status checked every 15 minutes (consultEfact); TTN's answer file can also be imported (its SigTTN signature is verified).
- [x] TTN reference and QR code stored on the invoice and printed on the PDF; rejections alert managers.
- [x] Scope is a setting: none / customers with a tax number / all / chosen customers, a start date, optional product categories (activities), and a per-customer always/never.
- Setup guide: [EL-FATOORA.md](EL-FATOORA.md).
- Verified against TTN's own signed example: both its signatures verify with this code, and the document digest is identical.
- Limits: TTN's service only answers subscribers, so sending was tested against a simulated TTN; the SOAP parameter spelling is a setting until checked against TTN's WSDL. Server-side signing is not ANCE-approved (homologuée). No note d'honoraire / décompte / export types, no FODEC lines, no automatic SFTP upload.
- GD added to both backend images (the PDF library needs it for the QR code).

## 11. Platform ✅
- [x] HTTPS in production: Caddy in front (Let's Encrypt for `ERP_DOMAIN`, self-signed on localhost), HTTP redirected, HSTS on real domains, the scheme passed through nginx to Laravel. See [HTTPS.md](HTTPS.md). Tested on throwaway containers; a real certificate needs a server with a public domain.
- [x] Two-factor login: authenticator-app codes (TOTP, checked against the RFC 6238 test vector), QR code to set it up, 8 one-time recovery codes, codes accepted once, 5 wrong codes lock it for 15 minutes, secret encrypted at rest, admins can switch it off for a user. Per user, not enforced by role.
- [x] Frontend and end-to-end tests: Vitest + Testing Library (translations complete in the three languages — it caught a broken Arabic hint —, amount formatting, login with two-factor), Playwright against the running stack in the installed Edge. Frontend tests run in CI. See [TESTING-AND-API.md](TESTING-AND-API.md).
- [x] Production db image with pgvector (backups restorable into prod).
- [x] API documentation: Scribe, at `/api/docs` with an OpenAPI 3 file (405 endpoints; input fields for 146). On in dev, `API_DOCS=true` in production.
- [x] Product default TVA rate: each product can have its own rate (else the company's), used by sales, purchases, POS, reorders and RFQs. Reorder and RFQ purchase orders used to get 0 % TVA.
- Also fixed: an API call without a token and without `Accept: application/json` answered 500 instead of 401.
- Dependencies: the 96 advisories in locked backend packages were cleared (minor updates only), then league/commonmark 2.11.1 for an advisory published 2026-12-22. CI is green: audit, 463 backend tests, frontend tests and build.

---

# Second list (items 12 onward)

Gaps found after items 1–11, compared with Tunisian law in 2026, Tunisian ERPs and Odoo.
Same order rule and common DoD as above. Legal points come from Tunisian press, to confirm
with a chartered accountant against the official texts.

## 12. TEJ — retenue certificates on the DGI platform ✅
Since 1 January 2026 retenue certificates must be issued on TEJ (tej.finances.gov.tn); fine 30 % of the tax withheld, at least 50 TND per certificate. Due by the end of the month after the payment.
- [x] Monthly XML file in the DGI format (cahier des charges TEJ-CCT-RS V2.0, June 2024, downloaded from jibaya.tn), named `MATRICULE-YYYY-MM-ACTE.xml`, checked against the official schema TEJDeclarationRS_v1.0.xsd and its two code lists (copied unmodified into `backend/resources/tej`). One certificate per supplier payment with a retenue; operations split by TVA rate of the bill, amounts in millimes, adding up exactly.
- [x] Per month: certificates with their state (to file / in a draft file / on TEJ / cancelled), missing data listed before the file can be built (company and supplier matricule fiscal, CIN + birth date, passport / carte de séjour + country, address, e-mail, phone, operation code).
- [x] Suppliers carry how TEJ identifies them, residence, activity and an optional operation code; each retenue type carries its DGI operation code (purchases RS7_000001, honoraires RS2_000001/2, loyers RS1_000001/2).
- [x] Filing recorded (date, reference); rectificative files (act 1) add late payments and send again or cancel filed certificates; drafts can be deleted, filed files are kept.
- [x] The number TEJ gives a certificate can be recorded and is printed on the ERP's certificate.
- [x] TEJ deadline in the fiscal calendar (done once nothing is left to file), alerts before and after it, fine at risk shown (30 %, minimum 50 TND per certificate).
- [x] Closes the open point of item 3.
- Notes / limits:
  - The DGI's published TEJISOPaysDevises.xsd closes one enumeration twice (after IDR), so it is not valid XML; the files in the repo are unmodified and only that duplicate tag is removed in a temporary copy used for validation (`TejService::schemaPath`). If the DGI publishes a corrected file, replace the three files.
  - The schema v1.0 covers rents, honoraires, purchases ≥ 1 000 TND, capital income, dividends, sales of property and non-residents — not salaries (they go in the déclaration de l'employeur, item 6). TEJ announced extra certificate types in September 2026; check jibaya.tn for a newer schema.
  - Upload to TEJ is manual (TEJ publishes no API); the numbers TEJ gives certificates are typed back by hand.
  - Personne morale / physique comes from the matricule fiscal category (M = PM). Purchases from companies taxed at 15 % / 10 % need RS7_000002 / RS7_000003 set on the supplier.
  - Retenues on TVA by public bodies (RSTVA25) are item 15; foreign-currency payments (Devise) are not produced (payments are in TND).

## 13. Annual stock count and livre d'inventaire ✅
- [x] Count sessions per warehouse (all active products, or chosen categories), with one line per product and one per lot for products tracked by lot. Book quantities are captured at the start and the counted products are frozen in that warehouse: sales, receipts, transfers and manual movements of them are refused until the count is validated or cancelled. One open count per warehouse.
- [x] Counted quantities typed in several passes, with a note per line; validation refuses uncounted products unless you confirm they are at zero.
- [x] Validation posts each difference as a stock adjustment (reference INVT-YYYY-NNNN) and its value at average cost HT: surplus Dr Stock / Cr 603 Variation des stocks, shortage Dr 603 / Cr Stock (new account 603 and mapping `inventory_variation`). Lots take their counted quantity.
- [x] Livre d'inventaire at a date (PDF, numbered pages "Page n / N"): physical counts of the year, stocks (quantity at the date rebuilt from later movements × average cost HT), fixed assets (gross, depreciation booked to the date, net), customer and supplier balances, balance of the accounts.
- [x] Count sheet for the warehouse team (PDF), with an option to hide the book quantities (blind count) and signature lines.
- Also fixed: stock movements were dated by the database clock (UTC) instead of the application clock; they now follow the app timezone.
- Notes / limits:
  - Stocks in the livre d'inventaire are valued at the current average cost, which equals the cost at the date only if nothing was received after it: print it at closing. Depreciation counts only what was booked to the ledger (item 9).
  - The legal livre d'inventaire must also be kept unaltered (côté et paraphé, or an approved electronic process): the PDF is the content to print and keep, it is not a legal signature.
  - A count of a warehouse with lots does not split the product difference between lots automatically: the product quantity and each lot quantity are counted separately.
  - The demo customers show a credit total because of the demo cheques recorded without sales (see item 9).

## 14. Year-end filings ✅
- [x] État de résultat in the NCT model (modèle de référence, by nature), current and previous year, with the headings and codes of liasse form F6003; screen and PDF.
- [x] Notes aux états financiers (PDF): accounting framework and policies (proposed text, editable per year), key events, events after closing, other information (typed per year); fixed assets and depreciation movements, provisions (opening / change / closing), loans and leasing by maturity (< 1 year, 1–5, > 5), off-balance-sheet commitments (traites discounted not yet due, future leasing rents) generated from the books.
- [x] Liasse fiscale on TEJ, cas général, in the DGI format (cahier des charges "Liasse fiscale — cas général" and its schemas of November 2025, downloaded from jibaya.tn and copied unmodified into `backend/resources/liasse`): F6001 bilan actif (gross, depreciation, net, net N-1), F6002 passif (N, N-1), F6003 état de résultat (N, N-1), F6004 flux de trésorerie, modèle autorisé (N, N-1). Files named `F6001-MATRICULE-YEAR.xml`, zipped, nature (provisoire / définitive) and act (spontané / rectification / régularisation) chosen at download. Each file is checked against its schema; every total is computed from the schema's own asserts, so the arithmetic rules hold by construction.
- [x] RNE pack: bilan, état de résultat, flux de trésorerie and notes as PDFs in one zip. Deadline in the fiscal calendar (31 July for a calendar year, seven months after closing); the liasse is filed with the IS return (already in the calendar).
- [x] Settings: liasse amounts in millimes (default) or dinars.
- Also fixed: the matricule fiscal parser only read the short form (without the code TVA); the full 13-character form "1234567A/B/M/000" is now accepted everywhere, and the liasse requires it (the DGI schema does).
- Also updated (item 12): TEJ operation codes to the DGI's September 2026 list, which adds RS10 salaries, RS2_000005, RS3_000002, RS6_000004, RS7_000006/7. The declaration schema itself did not change.
- Notes / limits:
  - **F6005** (tableau de détermination du résultat fiscal) and **F6007** (faits marquants, meetings and resolutions) are not produced yet. F6005 has conditional rules (deficits, deferred depreciation, provisions capped at half the profit) that need their own work; item 5's IS return gives its main figures.
  - The DGI schemas never state the unit of amounts (whole numbers): millimes by default, a setting — confirm with the accountant or on a provisional filing.
  - The account → heading mapping follows the Tunisian chart by code prefix (`LiasseMapping`); accounts with no heading go to "other" lines and are listed on the screen.
  - Passif line F60020040 is labelled "Sociétés du groupe et associés" twice in the DGI schema (040 and 042); staff balances (42x) go to 040, following the order of the asset side.
  - Cash flow (modèle autorisé): dividends, capital raised and loans come from balance changes; what the ledger cannot split stays in "autres flux d'exploitation" (shown on the screen) so the statement always ties.
  - The income statement modèle autorisé (by function) is not produced: the liasse uses the reference model, and allocating expenses to functions needs data the ERP does not keep.
  - Salary retenue certificates (RS10) on TEJ are now possible but not generated yet.

## 15. Special TVA cases ✅
- [x] Sales in suspension of TVA (art. 11 — exporters, totally exporting companies): customer regime "suspension" with the stamped purchase order number, date and validity. On confirmation each line keeps its price before TVA, its rate goes to 0 and the rate it would have carried is kept; the TVA left uncharged is recorded and printed with the legal mention on the invoice ("Vente en suspension de TVA … bon de commande visé n° …, TVA suspendue …"). A missing or expired document refuses the sale. The declaration shows the turnover in suspension and the TVA suspended.
- [x] Exempt customers under an attestation (number, date, validity): same mechanism, mention "Vente exonérée de TVA — attestation n° …", turnover exempt on the declaration. Alerts 30 days before a visa or attestation expires, and once expired.
- [x] TVA withheld by public bodies: customer flag "organisme public"; on an incoming payment the TVA retenue is typed from their certificate or computed (25 % of the invoice's TVA, in proportion to the amount paid, from 1 000 TND TTC — both settings). Posted Dr TVA déductible / Cr customer, settles the invoice with the cash and any IS retenue, and is deducted on the monthly declaration (its own line, separate from the IS retenue — closes the open point of item 3).
- [x] TVA on written-off debts: writing a doubtful debt off with a proof (judgment, PV de carence…) books the loss before tax and puts the TVA of the debt (share of TVA in the customer's unpaid invoices) back on TVA déductible; recorded in `vat_adjustments` and shown on the declaration as a régularisation. Without proof, the write-off is unchanged.
- [x] FODEC and droit de consommation per product: product "soumis au FODEC" (company FODEC rate) and droit de consommation rate; sale, POS and credit-note lines keep both rates. Both are computed on the price before tax and are in the TVA base (TTC = HT + FODEC + DC + TVA). They are posted to 4371 FODEC and 4372 droit de consommation instead of revenue, shown on the invoice, sent in El Fatoora (TEIF taxes I-162 FODEC and I-161 droit de consommation at invoice level), declared from the invoices (a droit de consommation typed by hand is still added) and, when paid, cleared from 4371 / 4372 instead of being a cost.
- Notes / limits:
  - Web sources were thin on these points; the rules follow the Code de la TVA as generally applied (art. 11 suspension, 25 % TVA retenue from 1 000 TND by the State, local authorities and public establishments, FODEC 1 % on the price before tax, FODEC and DC inside the TVA base). Rates and thresholds are settings — confirm them, and the conditions for recovering TVA on bad debts, with the accountant.
  - FODEC used to be computed on the whole turnover at the company rate and booked as a cost; now only products marked "soumis au FODEC" carry it. Mark the products concerned.
  - TVA retenue is handled when we are paid by a public body, not when we withhold it ourselves (the company is not a public body).
  - The suspension / exemption mention is on the PDF invoice; TEIF lines carry a 0 % rate but no free-text mention.
  - POS tickets are always at the normal regime (walk-in customers).

## 16. Cash payments over 5 000 TND ✅
- [x] Supplier payments in cash from the limit (the payment itself, or the bill it settles reaches it) are listed with the fine of 20 %, at least 2 000 TND (settings); the corporate tax page shows their total and fine as a warning, to add back if the fine is not paid.
- [x] Customer receipts and POS tickets kept in cash from the limit need the client identified: a customer with a tax identifier, or the payer's name and ID typed in (the POS asks for them only above the limit). A manager can record one without, knowingly; it is then listed with the 8 % penalty at risk. Cashiers cannot override.
- [x] Yearly page "Espèces ≥ 5 000 TND": both lists with totals, fines and penalties, CSV export. Limit, rates and minimum are settings (Localisation).
- Notes / limits:
  - Per the press: the finance law 2026 removed the ban on cash payments of 5 000 TND or more (art. 45 LF 2019); expenses so paid are deductible against the 20 % fine (LF 2023), and a seller who does not identify a client paying in cash owes 8 %. To confirm with the accountant.
  - The fine is an estimate shown for the return; it is not posted (it is paid separately).
  - Splitting one operation into several cash payments under the limit is caught only when they settle the same supplier bill.
## 17. Labour law in payroll and HR ✅
- [x] Tunisian public holidays: the 8 national holidays repeat every year (17 December replaces 14 January since decree 2021-223); Islamic holidays are typed each year, with a reminder from December when next year's are missing. Used to count leave days, to move tax deadlines and the cheque follow-up count past holidays.
- [x] Leave accrued each month (setting, default 1 working day per month worked, Code du travail), counted in jours ouvrables (Sundays and holidays excluded, Saturday a setting); opening balance per employee; balance at month end on each payslip.
- [x] Overtime on the pay run: hours × base salary ÷ monthly hours of the weekly regime (48 h → 208 h) × (1 + rate); rates are settings (+25 %, +50 %, +75 %, holidays +100 %).
- [x] Salary grids per convention collective (category × échelon, years before the next one): hiring on a cell sets the base salary; steps due are listed, notified and applied; salary history kept.
- [x] Attestation de travail and attestation de salaire (last N approved payslips) as PDF.

Notes:
- Paid or unpaid holidays and overtime rates depend on the convention collective: defaults are editable, confirm them with your accountant.
- Leave accrual is computed, not stored: sick or unpaid leave doesn't reduce it, and seniority extra days are not added.
- Absences are not deducted from pay automatically.

## 18. Imports and customs ✅
- [x] Import file on a received purchase order: declaration number, date, office, customs value, duties, other taxes, TVA paid at customs (deductible, own line on the declaration and the VAT report) and income-tax advance (credited on the IS). Payment of customs clears account 4373.
- [x] Frais d'approche (transport, transit, insurance, other) spread by value, weight or quantity, duties by value, into the average cost; the share of units already sold goes to cost of goods sold. Cost shown before validating. One supplier bill created per cost.
- [x] Foreign-currency supplier bill at the customs exchange rate; paid in full or in parts at the bank's rate, the difference going to 655 (loss) or 756 (gain).

Notes:
- Amounts are typed from the customs declaration: no duty, TVA or advance rate is built in.
- One import file per fully received order; a validated file cannot be reversed.
- Customs are paid by the company itself, not advanced by the transitaire.
- Foreign bills still unpaid at year end are not revalued at the closing rate.

## 19. Banking tools
- [x] Bank statement import (CSV, text or Excel .xlsx): columns recognised from their headers or chosen by hand, remembered per account; certain matches proposed on the reconciliation page and confirmed together.
- [x] Bordereau de remise for cheques and traites (PDF); creating it deposits those still in hand.
- [x] Printing cheques and traites on bank forms: positions in mm per account, test print, amount in words in French or Arabic.
- [x] Salary transfer file described per bank account (separated or fixed-width), plus a transfer order PDF; refused while a RIB is missing or fails its control key.

Notes: no Tunisian bank's file layout or form dimensions were found published, so the default file is a simple CSV and the print positions are starting values. Old .xls files must be saved as .xlsx. A bordereau cannot be cancelled once created.

## 20. Approved cash register (only for on-site consumption businesses)
Since 1 July 2026 cafés, restaurants and similar need a register approved through NACEF and connected to the Ministry of Finance platform.
- [x] What homologation requires, what is done and the integration points: `docs/CAISSE-NACEF.md`. On-site consumption is a setting, off by default.
- [x] Journal of tickets that cannot be changed (numbered, chained, control and export); sale, refund, training, pro-forma and copy tickets with the mandatory content
- [x] Refunds as opposite tickets (stock, TVA, ledger, drawer); daily closing reports, automatic at 00:05; catalogue prices locked in on-site mode; breakdown log
- [x] Fixed: closing a till counted the change handed back as cash still in the drawer
- Not done, needs the user's publisher account on homologation.nacef.tn: S-MDF client, signature, QR code, sending. Approval itself is an official process. Until then the tickets say « ticket non fiscal ».

## 21. Odoo features (optional, for later)
- [x] Inventory: partial deliveries with backorders, picking lists and delivery notes. A sale can be confirmed "in several parts": stock and cost move with each shipment, the remainder stays on backorder or is closed with a credit note. A partly received purchase can be closed too.
- [x] Inventory: barcodes. One code per product (EAN-13, UPC or any code), internal codes for products without one, labels on A4 sheets or a label roll, scanning at the cash register, in stock counts and on receipts.
- [x] Inventory: multi-step routes, set per warehouse. Reception in 1 to 3 steps (receive, check, store) and delivery in 1 to 3 steps (pick, pack, ship). Goods between two steps stay in the stock value but cannot be sold. Rejected goods are returned to the supplier (order reopened, debt and TVA reversed), scrapped as a loss, or accepted. A sale leaves only once prepared; what was picked but not shipped goes back on the shelves.
- [x] Accounting: budgets by account and month against the ledger (approval, alert when an expense goes over), prepaid expenses (471) and deferred income (472) spread by month and posted daily by the scheduler, sales invoiced but not delivered taken out of the income at a closing date.
- [x] Accounting: early repayment of loans, in full or in part (shorter loan or smaller instalments), and leasing buy-out, with the bank's interest, penalty and TVA. TVA on leasing rents and bank commissions now reaches the TVA report and the monthly declaration.
- [ ] Accounting: multi-company consolidation.
- [x] Sales: online signing of quotes. The customer opens their link (FR/EN/AR), accepts and signs, or refuses with a reason; validity date; signed PDF frozen with its fingerprint, name, time and IP; alerts; optional automatic confirmation. It is a simple electronic signature, without a certificate.
- [x] Maintenance app: equipment (linked to the fixed assets, with user, place and warranty), breakdowns reported by any employee, assignment to a person or an outside repairer, planned services that open themselves and come back, alerts for late jobs and ending warranties, and the cost of each repair from supplier bills, parts taken from stock or noted amounts.
- [ ] Apps not present: recruitment, appraisals, fleet, planning, quality, field service, rental, website and e-commerce, e-signature, surveys, events.

## 22. Scan any paper ✅

- [x] Upload or photograph any paper (STEG, SONEDE, phone, receipt, shop ticket, supplier invoice; PDF or image) on Finance > Scan a paper.
- [x] Read on this computer only, twice: a vision model (qwen3-vl, through Ollama) and the printed text (Tesseract, French and Arabic). The two are compared.
- [x] Booked by itself when nothing is in doubt: supplier, expense account, deductible TVA, timbre, payment. Otherwise it waits on the page with the reason.
- [x] A receipt settles the bill already booked; the invoice of received goods is matched with its order; duplicates are refused; a declared month moves to today.
- [x] Correct, undo (opposite entries), read again. The category chosen for a supplier is remembered.
- [ ] Try it on real STEG, SONEDE and supplier papers: only made-up samples were used so far.
