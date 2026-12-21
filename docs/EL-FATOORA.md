# El Fatoora — electronic invoices (Tunisie TradeNet)

The ERP builds each invoice and credit note in TTN's **TEIF** XML format,
signs it (**XAdES-B, RSA-SHA256**), sends it to El Fatoora and stores TTN's
answer. Once TTN accepts an invoice, its reference and QR code are printed on
the invoice PDF.

The menu entry is **Factures électroniques**, for admins and managers.

## Sources

All files were downloaded from TTN's download page
(<https://www.tradenet.com.tn/telechargement>, "Specifications_techniques_Elfatoora.zip"):

| Document | Used for |
|---|---|
| `1_8_9_XSD_withoutSig.xsd` (TEIF schema 1.8.9) | Copied unmodified to `backend/resources/teif/teif-1.8.9.xsd`; every file is checked against it |
| `Guide-Implementation-TEIF_V2.0.pdf` | Codes (I-11 invoice, I-12 avoir, I-62 supplier, I-64 customer, I-1601 timbre, I-1602 TVA, I-17x amounts) |
| `Specifications_Techniques_Signature_Fournisseur_V3.0.pdf` (29/05/2026) | The `SigFrs` signature block |
| `Politique_Signature_Electronique_Tunisie.pdf` (in force since 30/06/2025) | Policy OID `2.16.788.1.2.1.3` and its SHA-256 hash |
| `Spécifications web services v5.pdf` | `saveEfact` / `consultEfact` |
| `Spec FTP v2.0.pdf` | File naming (`<invoice number>.xml`) |
| `exemple_signe_elfatoora.xml` | Cross-check: both signatures in TTN's own example (supplier and TTN) verify with this code, and the document digest matches |

## 1. Choose which invoices are concerned

**Paramètres › Localisation › Facturation électronique**:

- **Factures concernées**: none, customers with a tax number (B2B), all invoices, or only customers marked "always".
- **À partir du**: invoices issued before this date are left alone.
- **Seulement ces activités** (optional): only invoices selling products of the ticked categories.

Each customer also has **El Fatoora pour ce client**: per company setting, always, or never.
The customer's **country** decides the identifier type: Tunisian customers
use their matricule fiscal (I-01), CIN (I-02) or carte de séjour (I-03); a
foreign customer uses their own tax number (I-04).

The law has changed in recent years (the 2026 finance law, article 53, widened
the obligation to services companies). Confirm with your accountant which of
your invoices are concerned.

Your **company's full matricule fiscal** (13 characters: 7 digits, key, TVA
code, category, establishment) must be filled in, plus its name and address.
The "À préparer" list shows what is missing for each invoice.

## 2. Signing certificate

TTN accepts any certificate issued by the ANCE (TunTrust): ID-Trust, Cachet
Entreprise, DigiGo, Mobile ID.

- **Certificate as a file (.p12 / .pfx)**: put it on the server and set, in `.env`:

  ```
  ELFATOORA_CERTIFICATE_PATH=/app/storage/app/private/elfatoora.p12   # the default
  ELFATOORA_CERTIFICATE_PASSWORD=...
  ```

  `*.p12` and `*.pfx` are in `.gitignore`. Never commit a certificate. The
  **Signer** button then signs on the server.

- **Certificate on a USB key, DigiGo or Mobile ID** (it cannot leave the device):
  download the XML (named after the invoice, as TTN requires), sign it with
  your signing tool, and use **Importer un fichier signé**. The ERP refuses a
  file whose content differs from the prepared invoice, or whose signature does
  not match.

TTN states that the signing solution must be approved (homologuée) by the ANCE.
This ERP produces the exact format TTN documents, but it has not been through
that approval. Check with TTN or the ANCE before using its server-side signing
in production; signing with an approved tool and importing the file is always
possible.

## 3. Sending

- **Web service**: TTN gives the address, login and password with the
  subscription (the service only answers subscribers). Set them in `.env`:

  ```
  ELFATOORA_URL=https://...                # must be https
  ELFATOORA_LOGIN=...
  ELFATOORA_PASSWORD=...
  ELFATOORA_PARAM_STYLE=named              # or "arg" if TTN's WSDL names the parameters arg0, arg1...
  ```

  Restart the backend and the scheduler. **Envoyer** then deposits the signed
  invoice (`saveEfact`), and the scheduler asks TTN every 15 minutes what became
  of it (`consultEfact`). It can also be checked by hand.

  The published specification names the parameters but not how they are
  spelled in the SOAP message. Check TTN's WSDL once you have access, and set
  `ELFATOORA_PARAM_STYLE` to match.

- **TTN portal or SFTP**: deposit the downloaded signed file yourself, then
  import the file TTN returns. It must carry TTN's reference and TTN's
  signature (`SigTTN`), which the ERP verifies.

## Statuses

| Status | Meaning | Possible actions |
|---|---|---|
| Préparée | TEIF built and checked against the schema | Sign, download, rebuild |
| Signée | Signature added and verified | Send, download, rebuild |
| Envoyée | Deposited, awaiting TTN | Check the status |
| Acceptée | TTN reference (and QR code) stored, printed on the invoice | — (final) |
| Rejetée | TTN's reasons are shown, managers get an alert | Fix, rebuild, sign, send again |

Safeguards:

- A sent or accepted invoice can no longer be rebuilt.
- Sending is claimed in the database first, so two clicks cannot deposit the same invoice twice.
- If TTN does not answer, the invoice stays "Envoyée" (it may have arrived). It goes back to "Signée" only if TTN has no trace of it 30 minutes later.

## Not covered

- Annex types other than invoice and avoir (I-13 note d'honoraire, I-14 décompte, I-15 export).
- FODEC and droit de consommation lines (they are not on ERP invoices yet).
- SFTP transfer from the ERP: files are named for it, but the upload is manual.
- Checking that the signing certificate is trusted and not revoked: TTN does this when it receives the file.
