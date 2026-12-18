# Changelog

## 1.5.1

- The README and the doc comments describe the PDF/A-3 check of a Factur-X PDF: `validateFacturX` returns `$result->data['pdfaValid']` (`true`, `false`, or `null` when the file was not checked), and each broken PDF/A-3 rule is a finding with the layer `pdfa` and a rule id like `PDFA-6.3.2-1`.

## 1.5.0

- Invoices take `paymentDetails.paymentAccounts`, a list of payee bank accounts with `paymentAccountIdentifier`, `paymentAccountName` and `bic`, so one invoice can name several accounts. The first entry is the main account. Invoice data that `extractJson` and `parseJson` return carries the same list.
- Migration: `paymentAccountIdentifier`, `paymentAccountName` and `bic` on `paymentDetails` are deprecated; use `paymentAccounts[0]` instead. They will be removed in the next major version. Until then the client sends them as `paymentAccounts[0]` and raises an `E_USER_DEPRECATED`.
- The README and the `create-cii-and-embed` example pass the `schema` option of `createCii`: `d16b` (the default) validates the CII against the generic UN/CEFACT CII D16B schema, `facturx` against the Factur-X schema of the declared profile.

## 1.4.0

- Add `extractMeta`, which tells what a file is (a ZUGFeRD or Factur-X PDF, a CII or UBL e-invoice with XRechnung included, or a regular PDF or other file), with the declared profile, the validation endpoint to call next and whether the invoice embeds attachments. A file that is no e-invoice is a normal result, not an error.
- Add the `detect-file-type` example: detect a file and validate an e-invoice with the matching method.
