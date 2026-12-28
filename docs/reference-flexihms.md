# FLEXIHMS as a reference for the grocery and supermarket POS

| | |
|---|---|
| Date | 2026-12-27 |
| Source | `D:\Flexiata\FLEXIHMS`, read only: its plans, models and print client. Nothing there was changed or run |
| Owner direction | FlexiPOS targets **groceries and supermarkets, single or multi-branch**. FLEXIHMS is a reference for the POS, not a template: it is mostly restaurant. FlexiPOS keeps its own print agent |
| Related | [backlog.md](backlog.md) · [database.md](database.md) · [architecture.md](architecture.md) |

FLEXIHMS is a hotel system with a mature restaurant till. Its cash control, offline till, stock and purchasing carry over. Its ordering model (tables, kitchen tickets, menus) does not. Its own gap analysis lists barcode selling and weighed items as **not built** (G18). FlexiPOS is already ahead of it there: the till has a scan field, a scan queue, keyboard shortcuts and weight entry (T-037).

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

From FLEXIHMS's own list of gaps in its purchasing process (§10): goods receipts post nothing to the ledger until the bill is approved; the same receipt can be billed twice; approval ignores price variance; a partly received order cannot be closed. The FlexiPOS design posts at goods receipt ([database.md](database.md) §7.2). The other three should be checked when supplier invoices are built (FP-255).

---

## 2. Leave out

Tables and floor plans, kitchen and bar tickets, kitchen display, courses and seats, covers, waiter app, guest QR ordering, recipes and menu engineering, modifiers, happy hour, service charge, tips, room charge, folios, day-out and stay packages, buffet.

The restaurant module stays where it is, FP-293 in Phase 6. Nothing in Phases 1 and 2 should wait for it.

---

## 3. What a supermarket still needs

**Already built or planned:** scan-first till with keyboard shortcuts and weight entry (T-037, against a mock API so far), PLU and weighable products (T-027), scale-label barcodes (FP-423), repacking bulk goods (FP-257), a live scale (FP-258), several barcodes per product, price lists, branch prices, stock per location, transfers and counts.

| # | Gap | Why the current design is short | Row |
|---|---|---|---|
| S-1 | **Several prices on one barcode** | Old and new stock share a barcode with different printed prices. `batches` holds a cost but no selling price or maximum retail price | FP-588 |
| S-2 | **Supermarket promotions** | `buy_x_get_y` is a known discount type with no arithmetic yet. Mix-and-match, "3 for 500" and basket-value offers are not modelled | FP-589 |
| S-3 | **Shelf labels** | No flow to print labels for new products and changed prices | FP-590 |
| S-4 | **Empty bottles** | No bottle types, tender or pay-out | FP-591 |
| S-5 | **Cash count by denomination, drop limit** | `cash_shifts` stores one counted figure | FP-592 |
| S-6 | **Branch replenishment** | Transfers are designed. Missing: a branch asking for stock, and suggestions from reorder levels | FP-593 |
| S-7 | **Counting by scanner while open** | Counts are designed as tables; counting during trading is not | FP-594 |

**Expiry at the till.** A normal product barcode does not say which batch was picked up, so the till can only *assume* first-expiry-first-out. S-1 needs the cashier to choose a price when there is more than one.

### Single and multi-branch

One product, one code path. A single shop has one branch and one location, and the screens should hide branch pickers, transfers and replenishment until a second branch exists. With several branches: products and prices are managed centrally with branch overrides, and stock, shifts and bill numbers belong to the branch.

---

## 4. The print agent: keep ours, learn from FlexiPrint

FLEXIHMS prints through a separate Windows agent, FlexiPrint. FlexiPOS already has its own (`print-agent/`, T-013 and T-015) with pairing, a durable queue, retries and ESC/POS receipts. **The owner decided on 2026-12-27 to keep the FlexiPOS agent.** Its source is here, while FlexiPrint's source (`printerConnector`) was not found on the development PC.

FlexiPrint's client contract shows what our agent still lacks. The left column is from the "Not done yet" list in `print-agent/README.md`.

| Missing in our agent | In FlexiPrint | Row |
|---|---|---|
| Sinhala and Tamil receipt text, which prints as `?` today | Accepts images; its handling of Sinhala text was not checked | FP-595 |
| Label printing | `label` job for TSPL printers, with the sticker size sent in each job | FP-596 |
| Barcodes, QR codes and logos in the document model | Barcode, QR and image blocks | FP-596 |
| A4 and A5 invoices | `pdf` job, laid out by the server | FP-596 |

Two rules worth copying: opening the cash drawer requires a user and a reason, and is audited; and a client never says "printed" when Windows has only accepted the job.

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
