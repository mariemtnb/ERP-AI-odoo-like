# Approved cash register (NACEF): what the law asks, what the ERP does

**This ERP is not an approved register.** Approval (*homologation*) is granted by the Ministry of Finance to a software publisher and its product. Until then, a business that serves food or drinks on site must use a register from an accredited supplier.

## Who is concerned, and when

Businesses that sell food or drinks to be consumed on site, as a main or secondary activity.

| Who | From |
|---|---|
| Companies: classified tourist restaurants, tea rooms, cafés of 2nd and 3rd category | 1 November 2025 |
| Other companies | 1 July 2026 |
| Individuals, régime réel with monthly declarations | 1 July 2027 |
| Other individuals | 1 July 2028 |

Texts: article 59 ter of the income tax code, décret 2019-1126 of 26 November 2019, arrêté of 14 October 2025. Penalties: article 94 of the Code des droits et procédures fiscaux.

## Requirements and state

| Requirement (décret 2019-1126 and NACEF's FAQ) | In the ERP |
|---|---|
| No function to change or delete a transaction (art. 4) | Done: `pos_tickets` and `pos_closures` refuse UPDATE and DELETE in the database; each row holds the SHA-256 of the previous one |
| Corrections by "plus" and "minus" entries | Done: a refund is an opposite ticket |
| Prices and TVA not changeable during the sale (art. 4) | Done when "on-site consumption" is on |
| Sale, refund, training and pro-forma tickets (art. 5) | Done, with the words required on the ticket |
| Daily closing and financial report (art. 6) | Done: by hand, or automatically at 00:05 |
| Mandatory ticket content (art. 7) | Done, except the module ID (IMDF) and the QR code, which only the ministry's module can give |
| Copy with a different number (art. 7) | Done: the original prints once |
| One identifier per agent (art. 12) | Done: the user account |
| Breakdowns: 3 days each, 10 days a year, declared (art. 13) | Log and counters done; the declaration is made on NACEF |
| Module de données fiscales (S-MDF or E-MDF), electronic signature, sending | **Not done**: connection point ready, see below |
| Traces of the software and operating system, alarms (art. 4), `/log/` calls | **Not done**: they go through the S-MDF |
| Certificate per register, warning 30 days before it expires | **Not done**: depends on the S-MDF |
| Mobile payment and ticket restaurant | **Not done**: the till takes cash, card and cheque |

Limit to know: the chain *detects* a change. Someone with full control of the server could remove the protection and rewrite the whole chain; only the ministry's signature prevents that. Keep the closing PDFs outside the server.

## Getting approved (the publisher's steps)

1. Create a publisher account on <https://homologation.nacef.tn> (matricule fiscal, CIN of the legal representative, e-mail, mobile).
2. Read the *Cahier des charges techniques et fonctionnelles* and the *Manuel des procédures techniques* there. They are not public, so **nothing in this ERP was checked against them**.
3. Ask for a test environment (software type, version, fixed public IP, OS), declare the test equipment, get a test IMDF, the test S-MDF and a test certificate.
4. Write the client (below) and run the integration tests.
5. File the homologation request. To sell the register, also get accredited as a supplier (technical support, maintenance contract, on-site inspection).
6. Any later "major" version must be approved again.

Help: 81 100 400 (Centre d'information fiscale à distance).

## Connecting the module

`App\Services\Pos\FiscalDataModule` has two methods, `connected()` and `sign(array $ticket)`. `sign` is called inside the sale's transaction, before the ticket is recorded and printed, and returns `imdf`, `reference`, `mode` (ONLINE or OFFLINE) and `qr`. Bind the real client in `AppServiceProvider` in place of `NoFiscalDataModule`; the ticket then prints the IMDF, the reference and the QR code.

To settle with the technical manual:

- the states and errors NACEF's FAQ names: 509 not synchronised (synchronise again), 518 certificate expired, 522 server error
- the first synchronisation returns a "Ticket Zéro" that must be printed
- synchronising needs the certificate's PIN and a one-time code: ask the user, never store them
- if a sale fails after the module signed, the signed ticket has no sale in the ERP: decide how to cancel it
- the offline mode and its QR code content

## Where things are

- Screens: **Point de vente** and **Tickets et clôtures** (tab *Consommation sur place* for the settings, journal control, export and breakdowns)
- Code: `app/Services/Pos/RegisterService.php`, `PosService::refund()`, `PosRegisterController`
- Command: `php artisan pos:close-days`
- Tests: `tests/Feature/PosRegisterTest.php`
