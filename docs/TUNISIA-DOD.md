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
- TVA retenue à la source suffered from public customers (25 %, form TVA section 3) is not separated yet from the IS retenue.
- TVA is paid from 4367, but sales still post TVA inside revenue (item 9): until then 4367 shows the payments only.
- [ ] Retenues and certificates exported in the format of the TEJ platform (tej.finances.gov.tn), if the company must file there.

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
- Open: `composer audit` reports 96 advisories in 15 locked backend packages (present before this work); CI's audit step fails until they are updated.
