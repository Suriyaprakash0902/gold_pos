# Known limitations & pending verification

Honest status at hand-over. Items here are not implemented, partly implemented, or need a professional check.

## Compliance – needs verification by a CA / legal advisor
* GST: invoice layout, HSN-wise summary, place-of-supply rules and the treatment of making charges / old-gold purchases
  follow common practice but have **not** been reviewed against current notifications. No GSTR-1 JSON / e-invoice (IRN) / e-way bill integration.
* Invoice numbering: `{prefix}/{FY}/{seq}` per location per financial year, gap-free inside a transaction; confirm it fits the 16-character limit for your prefixes.
* Cash limits (Sec. 269ST) and KYC for high-value old-gold purchases: only an ID-proof requirement above ₹2,00,000 is enforced.
* Hallmarking/HUID: stored and printed; no BIS portal verification.

## Functional gaps
* Costing is **weighted average** only; FIFO is not implemented (`inventory_cost_layers` not created).
* Purchase orders → partial goods receipt is not supported (an order is received in full when finalised).
* Stock count approval records variances; corrections must be raised as an adjustment (no one-click auto adjustment).
* No external metal-rate provider integration (manual entry; `source=provider` reserved).
* No payment-gateway integration; card/UPI are recorded with a reference number entered by the cashier.
* Product image upload and bulk barcode label sheet are minimal (single tag labels only).
* Purchase invoice attachments and exchange item photos have DB fields but no upload UI.
* PDF/print: Excel export is CSV (opens in Excel); no native .xlsx or PDF report export (reports print from the browser).
* Customer statement printing uses the browser print of the ledger view.
* Optional staff MFA works via *Password & security*; enforcing it per role is not configurable.
* Notifications are in-app only (no SMS / email / WhatsApp).
* OpenAPI 3 spec is not generated; `docs/API.md` lists all 160 routes.

## Not yet verified
* **No browser-driven end-to-end tests**: the UI was type-checked, built, and every page served by Vite; the full
  approval + billing flow was exercised against the live dev servers through the HTTP API. The Chrome extension was not
  connected during development, so screens were not clicked through visually.
* Docker images and `docker-compose.yml` were written but **not built here** (Docker is not installed on the dev machine).
* CI workflow is untested until pushed to GitHub.
* Performance targets (sub-200 ms cached reads, sub-1 s finalisation) have not been load-tested.
* Redis drivers are configured for production but development used the database cache/queue.
