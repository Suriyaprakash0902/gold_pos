# User guides

## Cashier
**Start of day**
1. Sign in → if the red banner says *rates not updated*, ask your manager (billing is blocked without today's rate).
2. **Cash Register → Open register**, enter the opening cash.

**POS bill (tagged jewellery)**
1. **POS** – the scan box is focused (<kbd>F2</kbd> any time). Scan the tag / barcode / HUID → item is added with its weight.
2. Search a product by name if there is no barcode. Bulk items (coins, loose gold) ask for gross & stone weight.
3. Click ⌄ on a line to change VA, making, stone charge or discount. Totals on the right are calculated by the server instantly.
4. Pick the customer (type name or mobile; *New customer* to add). Walk-in is used if none is chosen.
5. Old gold? Open **Old gold / silver exchange**, add item weight & tested fineness – the credit is deducted.
   Already-approved exchanges for the customer appear as checkboxes.
6. Payment: tap Cash / Card / UPI / Bank; split by tapping more than one. Card/UPI need the transaction number.
   Not paid in full → turn on *Credit sale* (registered customers only).
7. **Complete sale** (<kbd>F9</kbd>). Print A4 / A5 / 80 mm or download PDF, then **Next customer** (<kbd>Enter</kbd>).

**When something needs approval** (discount above your limit, changed rate)
1. A yellow strip appears with **Request approval** → write the reason → *Send request*.
2. The strip shows *Waiting for manager approval…* and updates by itself.
3. When it turns green (*Approved by …*) press **Complete sale**. If rejected you see the manager's reason.

**Quick Sale** – for weight-based billing without a product master: choose Gold/Silver, purity (rate loads
automatically), stock pool, weight, VA % or grams (they stay in sync), making, discount, payment → **Save & Print** (<kbd>F10</kbd>).

**Hold / quotation** – *Hold* (<kbd>F8</kbd>) parks the bill without touching stock; *Held bills* resumes it. *Quotation* prints an estimate.

**End of day** – **Cash Register → Close**, count notes by denomination. If the count differs, explain why; the
closing goes to your manager.

## Branch manager / business admin
* **Approvals** (badge in the top bar): *Waiting for me* lists every request you may decide. Approve, or Reject with a reason.
  You never see your own requests there – someone else must approve them.
* **Daily Metal Rates**: enter the 24K and 999 rates (per gram / 10 g / kg); other purities derive automatically unless you set them.
  Choose *Only <branch>* for a branch-specific rate.
* **Products**: Metal → Category → Subcategory → Purity, then making/VA defaults. Tagged items get stock through
  **Purchases** (each tag line) or **Inventory → Adjustments → Opening stock**. Print tag labels from *Tagged items*.
* **Purchases**: add lines, *Save & add to stock*. Users without `purchases.approve` send it for approval.
* **Stock transfers**: create at the source → send for approval → dispatch (stock goes *in transit*) → receive at the destination.
* **Inventory**: adjustments (loss/damage/gain) always go through approval; *Stock count* compares physical vs system;
  *Returns inspection* puts returned items back to stock or marks damaged.
* **Sales → invoice**: cancel (or request cancellation), collect dues, process returns (credit note / refund / reduce due).
* **Users / Roles**: create staff, give locations and roles. Role screen = permission matrix per module with
  discount & rate-change limits. You can only grant what you have.
* **Reports**: sales, purchases, inventory, profit (historical cost), exchange, GST (rate-wise, HSN). Export to Excel/CSV;
  *Background* for very large exports (you get a notification).
* **Settings**: invoice footer/terms, Tamil labels, rounding, exchange approval threshold, loyalty, logo.

## Super admin (platform)
1. Sign in at the same URL → set up the authenticator (mandatory) → Platform console.
2. **Businesses → Onboard business**: name, code, plan, end date, first location, admin login. Default roles, metals,
   purities (24K…9K, 999/925/800), categories, GST rates and chart of accounts are created automatically.
3. Open a business to: suspend / reactivate (reason required), renew subscription, add locations (plan limits apply).
4. **Read-only support session**: give a reason (10+ characters) and duration. You see the business screens with a red banner;
   nothing can be changed; the session is written to the business's own audit log.
5. **Security & activity**: login attempts, platform audit log, failed background jobs.
