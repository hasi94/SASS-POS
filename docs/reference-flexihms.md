# FLEXIHMS as a reference for the grocery and supermarket POS

| | |
|---|---|
| Date | 2026-12-27 |
| Source | `D:\Flexiata\FLEXIHMS`, read only: its plans, models and print client. Nothing there was changed or run |
| Owner direction | FlexiPOS targets **groceries and supermarkets, single or multi-branch**. FLEXIHMS is a reference for the POS, not a template: it is mostly restaurant. Its print agent may be used directly |
| Related | [backlog.md](backlog.md) · [database.md](database.md) · [architecture.md](architecture.md) |

FLEXIHMS is a hotel system with a mature restaurant till. Its cash control, offline till, stock and purchasing carry over. Its ordering model (tables, kitchen tickets, menus) does not. Its own gap analysis lists barcode selling and weighed items as **not built** (G18), so the core of a supermarket till has to be designed here.

---

## 1. Take the idea

Paths are relative to the FLEXIHMS root. Port rules and test cases, not files: its code is tied to hotels, outlets and folios.

| Area | What is worth taking | Where |
|---|---|---|
| Cash shift | Opening float, blind count, count by denomination, X and Z reports, pay-in and pay-out, cash-drop limit | `api/app/Services/Pos/PosSessionService.php`, `TillCountService.php`, `CashDenominations.php` |
| Tenders | One list of tenders shared by server and till; split payment; wallets as one tender with a provider list | `api/app/Enums/PosTender.php` |
| Refund and void | Reversing records with a reason and manager approval, never an edit | `api/app/Services/Pos/CheckReversalService.php` |
| Manager approval | PIN at the till; one-time code by SMS or email, bound to one action and its amounts | `PIN_APPROVAL_CHANNELS_PLAN_2026-11.md` |
| Offline till | A replay is a record, not a request; event time kept from the till; one money engine tested by shared fixtures | `POS_OFFLINE_PLAN_2026-09.md` §2 |
| Customer credit | Credit accounts, limits and collections at the till | `POS_CREDIT_ACCOUNT_PLAN_2026-09.md` |
| Empty bottles | A **tender**, not a discount, so tax does not fall; separate cash pay-out when bottles exceed the bill | `EMPTY_BOTTLE_RETURN_PLAN_2026-09.md` |
| Lots and expiry | First-expiry-first-out, lots on hold, an "untraced" lot so a sale is never refused | `api/app/Services/Inventory/LotLedgerService.php` |
| Bulk to packs | Turning 50 kg of rice into 1 kg packs, with loss absorbed into pack cost | `STOCK_CONVERSION_PLAN_2026-08.md` |
| Purchasing | Request, order, receipt, invoice, payment; maker cannot approve; market purchase in one screen | `PROCUREMENT_CURRENT_PROCESS_2026-11_EN.md` |
| Bill numbers | Separate unbroken series per outlet, each with its own start | `POS_BILL_NUMBER_OUTLET_PLAN_2026-10.md` |

### Do not repeat

From FLEXIHMS's own list of gaps in its purchasing process (§10): goods receipts post nothing to the ledger until the bill is approved; the same receipt can be billed twice; approval ignores price variance; a partly received order cannot be closed. FlexiPOS already posts at goods receipt ([database.md](database.md) §7.2). The other three need acceptance criteria in FP-254 and FP-255.

---

## 2. Leave out

Tables and floor plans, kitchen and bar tickets, kitchen display, courses and seats, covers, waiter app, guest QR ordering, recipes and menu engineering, modifiers, happy hour, service charge, tips, room charge, folios, day-out and stay packages, buffet.

The restaurant module stays where it is, FP-293 in Phase 6. Nothing in Phases 1 and 2 should wait for it.

---

## 3. What a supermarket needs that FlexiPOS does not yet have

**Already in the design:** several barcodes per product with pack quantities, price lists, branch prices, batches with expiry, stock per location, transfers, stock counts, cash rounding, loyalty and customer credit.

| # | Gap | Why the current design is short | Row |
|---|---|---|---|
| S-1 | **Scan-first till** | FP-236 leads with a product grid. A supermarket cashier works from scanner and keyboard: scan, quantity, next, pay | FP-242 |
| S-2 | **Weighed items** | No PLU code, no weighed flag, no rule for reading weight or price from a scale label's barcode | FP-243 |
| S-3 | **Several prices on one barcode** | Old and new stock share a barcode with different printed prices. `batches` holds a cost but no selling price or maximum retail price | FP-244 |
| S-4 | **Supermarket promotions** | `discounts` has percentage, fixed and buy-X-get-Y. Missing: mix-and-match across products, "3 for 500", basket-value offers | FP-245 |
| S-5 | **Shelf labels** | A label template type exists, but no flow to print labels for new products and changed prices | FP-246 |
| S-6 | **Empty bottles** | No bottle types, tender or pay-out | FP-247 |
| S-7 | **Cash count by denomination, drop limit** | `cash_shifts` stores one counted figure | FP-248 |
| S-8 | **Bulk to packs** | Production movement types exist, but no document creates them | FP-257 |
| S-9 | **Branch replenishment** | Transfers exist. Missing: a branch asking for stock, and suggestions from reorder levels | FP-258 |
| S-10 | **Counting by scanner while open** | Counts exist as tables; the flow for counting during trading does not | FP-259 |

**Weighed items, suggested order.** Support scales that print a barcode label first. They need no connection to the till, only a configurable barcode rule. A scale wired to the till comes later and needs new work: the print agent has no scale support in its client contract.

**Expiry at the till.** A normal product barcode does not say which batch was picked up, so the till can only *assume* first-expiry-first-out. S-3 needs the cashier to choose a price when there is more than one.

### Single and multi-branch

One product, one code path. A single shop gets one branch and one location at provisioning, and the screens hide branch pickers, transfers and replenishment until a second branch exists. With several branches: products and prices are managed centrally with branch overrides, and stock, shifts and bill numbers belong to the branch.

---

## 4. The print agent: use FlexiPrint directly

**Yes, use it.** It replaces building one from scratch in FP-220. It is already a .NET 8 Windows service with a loopback API, which is what [architecture.md](architecture.md) §16 asks for.

Checked on the development PC on 2026-12-27: version **0.1.8** is installed, the service `FlexiPrintAgent` (display name "FlexiPOS Print Agent") is running, and an unsigned request to `/v1/status` is refused with 401. **No test print was made.** The rest of this section comes from the client contract and plans in FLEXIHMS.

| Need | FlexiPrint | State |
|---|---|---|
| Receipts, 58 and 80 mm | `receipt` job; the agent does the layout | Ready to use |
| A4 and A5 invoices | `pdf` job | Ready to use |
| Cash drawer, with audit | On the receipt, or `/v1/open-drawer` | Ready to use |
| No double printing on retry | Same `jobId` is refused; create it once per sale | Ready to use |
| Shelf and pack labels | `label` job for TSPL printers | **Needs 0.1.9 or later** |
| Dot-matrix bills | ESC/P; type size and fonts | **Needs 0.1.12 or later** |
| Zebra (ZPL) labels | Not a listed printer language | Not available; `raw` might serve, untested |
| Weighing scale | Not in the contract | Not available |

### What FlexiPOS has to do

1. Copy `client/src/app/core/service/print-agent/flexiprint.client.ts` **unchanged**. Its request signature must match the agent byte for byte, so FlexiPOS behaviour goes in a wrapper around it.
2. Build receipts as the agent's block document. FlexiPOS templates produce blocks, not printer commands.
3. Pair each till. FlexiPrint uses a signing key read from the agent and a list of allowed web origins; the architecture describes a one-time code. Use the existing key first, and treat the key as a secret.
4. Say "sent to printer", not "printed". The agent's `Spooled` status only means Windows accepted the job.
5. Report agent status through the till at first. The agent's own cloud connection is specified in FLEXIHMS, but whether it was ever built was not confirmed.

### Risk: the source code

The agent's source is **not in FLEXIHMS**. Its documents place it at `D:\Projects\printerConnector` and say it was **not a git repository**. That folder does not exist on this PC; only installers and the installed program were found. FlexiPOS can use the installer as it is, but cannot fix or extend the agent until the source is found and put under version control (FP-249).

---

## 5. Differences to keep on purpose

| Topic | FLEXIHMS | FlexiPOS |
|---|---|---|
| Offline bill number | Provisional; the server gives the real one later | Final at print, from the terminal's prefix. **Keep** |
| Offline manager PIN | Refuses to keep a PIN check on the till, because a short PIN can be guessed from its hash | Plans to cache PIN hashes for offline sign-in (FP-238). **Review this risk in the FP-238 spec** |
| Credit, points and vouchers offline | Refused, since the balance is on the server | Not decided. Suggest refusing |

---

## 6. Questions for the owner

| # | Question | Suggestion |
|---|---|---|
| R-1 | When one barcode has two printed prices, should the till ask the cashier? | Yes, only when more than one price is in stock |
| R-2 | Empty bottles: buy back only, or also charge a deposit when selling? FLEXIHMS only buys back | Buy back first |
| R-3 | One journal entry per bill, or one per shift or day? Supermarkets make many small bills | Per shift, keeping the link to each bill. This changes [database.md](database.md) §7.1, so decide before FP-262 |
| R-4 | Where is the `printerConnector` source? | Needed before any agent change |
