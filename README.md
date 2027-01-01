# My IAPSNJ

Membership operations plugin for the Italian American Police Society of New
Jersey (IAPSNJ) website — version 4.x, built for the FluentCRM / FluentCart
stack that replaced Paid Memberships Pro.

**FluentCRM is the single source of truth.** WordPress users are credentials
only (nothing about a member is copied onto them; they get the WordPress role
of their membership); the membership application is collected on the
FluentCart checkout page; FluentCart payments set membership state; this plugin runs the workflow around them and ships the PMPro →
FluentCRM migration toolkit.

| Layer | Plugin | Role |
|---|---|---|
| Data | FluentCRM | member records (`member_type`, `paid_through`, `Paid-YYYY` tags …) |
| Application + payment | FluentCart | one checkout page: FluentCart's name / email / phone / address fields plus the application fields this plugin injects; orders, receipts, refunds; check payments as the offline method |
| Login | WordPress users | credentials and a role, linked to the member's CRM contact |
| Operations | **My IAPSNJ** | checkout application fields, membership automation, pending checks, reports, migration |

Documentation: [`docs/phase1-findings.md`](docs/phase1-findings.md) ·
[`docs/crm-schema.md`](docs/crm-schema.md) ·
[`docs/fluentcart-config.md`](docs/fluentcart-config.md) ·
[`docs/checkout-fields.md`](docs/checkout-fields.md) · [`docs/automations.md`](docs/automations.md) ·
[`docs/migration-runbook.md`](docs/migration-runbook.md) ·
[`docs/uat-test-matrix.md`](docs/uat-test-matrix.md) ·
[`docs/not-in-git.md`](docs/not-in-git.md)

---

## What it does

* **Membership state from payments** — on `fluent_cart/order_paid` /
  `fluent_cart/renewal_paid` (card at checkout, subscription renewal, check
  marked paid, or a check recorded by hand — one code path) the linked CRM
  contact gets `Paid-YYYY` tags, `member_type`, `paid_through` (never
  shortened; null for Lifetime/Honorary), loses `Payment-Pending-Check` /
  `Checkout-Abandoned`, gets a WordPress login if it has none, and the
  application is closed. Full refunds revert exactly what the order applied.
* **Term rule** — products carry no year and every payment covers one year. A
  payment before the renewal-season cutover (default Oct 1, Settings → Config →
  Membership Terms) covers through Dec 31 of that year; on/after it, through Dec 31 of
  the next year. Checks count from the deposit date.
* **Payment emails** (Settings → Emails) — what a membership payment sends,
  once per order and only after payment (never on application submitted):
  - *to the member*: FluentCart's receipt / renewal / Pay by Check emails are
    listed and linked, with a switch to stop each one **for membership
    purchases only**; plus an optional Welcome email (join) and Renewal email
    (renewal) of our own, with an editable subject and a message written in
    WordPress's editor (HTML), Preview and Send test; FluentCRM automations
    are listed and linked;
  - *to IAPSNJ staff*: the **President** and the **Membership Committee** get
    the same email (recipients, on join and / or renewal are set per group):
    one message for a new member and one for a renewal, each topped by a green
    **New member** / blue **Renewal** label with its own subject, written in
    the editor, so a note can sit above the application. The code
    **`{application}`** prints the whole application as one styled table:
    membership, contact (name, email, phone, mailing address), **every row of
    the checkout form for the member's level** (read from the Checkout
    Builder, so a new question appears by itself; unanswered rows show —) and
    the payment, order and CRM links. It is also available in the member's own
    emails (a copy without the payment / admin links). Other codes:
    `{first_name} {last_name} {full_name} {email} {phone} {member_type} {kind}
    {paid_through} {member_number} {order_number} {amount} {organization}`.
  - *test emails*: **Send tests to** (Settings → Emails, remembered per
    administrator; blank = their own address; up to five, comma-separated)
    decides where every Send test goes, never to the real recipients.
    Preview and Send test use the subject and message **as on the screen**
    (saved or not); each email has its own Save, Preview and Send test with
    its result shown under it. The President and the Committee are one table
    (Send, To, New member, Renewal).
* **Email design** — WordPress account emails (login details / set
  password, password reset, password or email changed, "New user
  registration"), FluentCart emails (receipts, check instructions) and the
  staff notices are sent in the same FluentCRM design as the
  automations and campaigns, with the IAPSNJ logo and the business name and
  address as footer (Settings → Emails → Email design: design, logo,
  footer, Preview, Send test).
* **Application inside the checkout** — the Join page is a set of buttons
  (one instant-checkout link per membership product). On the checkout page
  the plugin adds the application fields (the whole former onboarding form:
  department, rank, retirement date, union, date of birth, marital
  status, spouse, armed service, employer, referred by, additional
  information, certification), validates them server-side,
  stores them on the order and writes them to the CRM contact when the order
  is placed by check or paid. Logged-in members see them prefilled from the
  CRM (renewals). The **Checkout Builder** holds one or more checkout forms
  (duplicate a form to start a variant) and says which form each membership
  level uses: Regular (Lifetime uses the Regular form) and Associate. In a
  form: add fields, pick the type and where the answer is stored in FluentCRM
  (existing custom field, contact field, or a new custom field created on
  save), group fields under section headings, and switch on any other
  FluentCRM field from the Inactive list (hidden fields are never
  required). Rows are arranged by drag and drop, including between the
  active and inactive lists; a field indented under another is shown only
  when that field's answer matches (conditional display). Each form has a
  *View checkout* button that opens the real checkout showing it. A cart without a membership product (events, merchandise) shows no
  application fields and checks out with FluentCart's own fields only. No
  Fluent Forms.
* **Checkout page copy (4.16, 4.17)** — on a membership checkout the page and
  the application are titled by membership type (*Regular Member
  Application*, *Associate Member Application* …), the page is one column
  with the order summary between the application and Payment, the yearly
  line reads "$30/year, billed automatically", a note under the Discount
  Code field tells family members of a regular member to ask for a code,
  and Pay by Check is second with the dues mailing address and a note on
  USPS delays. Retirement date is asked only after "I am retired" is ticked. "Coupon" reads "Discount Code" on every storefront
  checkout. Details: `docs/checkout-fields.md` §2b.
* **Capitalised names and addresses** — first / last name, street and city
  are stored capitalised ("John McDonald, 12 Main St Apt 4B") on the
  checkout, in FluentCart's records and in the CRM, with the usual exceptions
  (McDonald, O'Brien, PO Box, 4B, III, NJ). Settings → Toolkit →
  *Names & Addresses* or `wp iapsnj capitalize` fixes the contacts already in
  the CRM.
* **Application tracking** — as soon as an email is typed at checkout the
  contact exists and is tagged `Checkout-Abandoned`, and an application row
  (join or renewal, decided from the contact's Paid history) is opened. The
  order reconciles to it through FluentCart's own cart ↔ order link.
* **Renewal link** — `[iapsnj_renew_link]` sends a logged-in Regular /
  Associate member to the configured renewal product's checkout and a
  visitor to the Join page; Lifetime / Honorary members get nothing.
* **Payments** (Membership → Payments) — **Open Invoices**: all unpaid check
  orders in one list; batch *mark paid* with deposit date and check numbers; the
  batch total is shown against the deposit slip. **Record Payment** for a member
  who never used the website: a check, cash in person or Venmo. **Manual
  Payments**: the log of check, cash and Venmo payments. **Stripe
  Payments**: every card payment taken through the site's checkout.
* **Reports → Generate** (4.44) — the size of the full current membership;
  filters for renewal (renewed for next dues year / not renewed yet / all),
  membership type and Freshly paid (last 14 days); then the list, a CSV and
  Avery 5160 address labels, named after the filters and the date and time.
* **Reports** (Membership → Overview → Reports) — applications awaiting
  payment, paid orders without an application, checks pending 30+ days,
  WordPress ↔ CRM orphans.
* **WordPress roles** — a role per member type and a "when expired" role
  (Settings → Config → Roles; staff accounts are never
  touched), and each user linked to its CRM contact. Member details are not
  copied onto WordPress users: the Profile Mirror / Profile Sync were retired
  in 4.35 (see the upgrade notes).
* **Expirations** — status tag `Member-Active` and the role are given on
  payment and taken away by a daily WP-Cron job once `paid_through` is past
  (grace period configurable); `wp iapsnj expire` and a Preview / Apply
  button on Membership → Overview → Lapsed. `Paid-YYYY` history is never removed.
  `member_status` follows the same rule (Active / Inactive / Lifetime);
  Deceased is manual and is never overwritten. Lapsed contacts get the
  Former Member tag.
* **Migration toolkit** — census, subscriber linking, address consolidation,
  Paid-YYYY backfill, Honorary/Lifetime from `pmpro_memberships_users`,
  member state, login verification, reconciliation, PMPro order CSV export.
  Dry-run everywhere, WP-CLI and wp-admin; a step run to the end is dimmed and
  marked complete.
* **Notes Search** — full-text search across FluentCRM notes with inline tags.
* **Built-in updater** — GitHub Releases.

## Requirements

| | |
|---|---|
| WordPress | 5.8+ |
| PHP | 7.4+ |
| Required | [FluentCRM](https://fluentcrm.com/) |
| Recommended | [FluentCart](https://fluentcart.com/) 1.6+ (+ Pro) |
| Optional | WP-CLI for the migration commands |

Without FluentCart the membership, checkout application, checks and
orphan-order features are inactive (the screens say so). Fluent Forms is not
used. Paid Memberships Pro is **not** required — its tables are read by the
migration if present.

## Installation

1. Download `my-iapsnj.zip` from the
   [latest release](https://github.com/S-FX-com/MyIAPSNJ/releases/latest).
2. Plugins → Add New → Upload Plugin → Activate.
3. My IAPSNJ → Settings → Toolkit → CRM Schema → *Create missing tags & fields*, review the
   application fields (the Department and Rank dropdown options are imported
   from the ACF field choices or the existing CRM values; *Fill empty
   dropdown options* re-runs that), set the
   renewal products and notification recipients, apply the "Pay by Check"
   label.
4. My IAPSNJ → Settings → Config → Product Mapping → map the FluentCart products, then build
   the Join page from the *Checkout links* it prints.

Upgrading from 3.x: data-version 5 removes the PMPro options/cron and
creates the applications table. Data-version 6 (4.1) removes the Fluent Forms
settings, adds `cart_hash` / `fields` to the applications table and seeds the
default checkout fields. Data-version 7 (4.2) converts product rows to *years
covered* and the checkout fields to the builder format. Data-version 8 (4.3)
adds the remaining onboarding-form fields to the checkout, shows the union
fields, fills empty dropdown option lists (ACF choices → CRM values →
built-in list) and creates the CRM custom fields those answers are written to
(existing fields are never modified). Data-version 9 (4.4) pointed the
Profile Mirror rows at the 4.x slugs (nothing to do since 4.35). Data-version 10 (4.7) moves the checkout field list and the
application heading / intro into the Checkout Builder as the form
"Membership application", used by both levels (the checkout looks the same
until the forms are changed). Data-version 11 (4.16) shows and requires the
date of birth in every checkout form.

## Admin screens (My IAPSNJ menu, `manage_options`)

The submenu is grouped under three headings, **Membership**, **Reports**
(4.44) and **Settings** (4.39). A page that holds several screens shows them as tabs. Slugs of the
screens that existed before 4.39 redirect to their new place, with the query
string kept.

| Group | Screen (tabs) | Slug | Purpose |
|---|---|---|---|
| Membership | Overview | `my-iapsnj` | **Summary** (counts, members by type, paid years, environment checklist), **Active**, **Lapsed** (grace period, expirations Preview / Apply now, data checks), **Reports** (open applications, orphan orders, aging, WP↔CRM orphans; aging threshold, go-live date) |
| Membership | Payments | `my-iapsnj-payments` | **Record Payment** (a member paid in person, by check or by Venmo without using the website), **Open Invoices** (unpaid "Pay by Check" orders: batch mark paid with check numbers and a deposit date), **Manual Payments** (the log of every check, cash and Venmo payment, searchable by member, check number or reference, with a Membership column showing what each payment did to the member or flagging one that did not update the CRM, with a **Retry** button on those rows; a payment whose tags are no longer on the member's CRM contact shows *Tag missing* with a **Re-attach tags** button), **Stripe Payments** (every card payment taken through the site's checkout, with filters and the same Membership column), **Recent Activity** (every payment of the last 30 days, card and manual together, newest first, with the same Membership column) |
| Membership | Notes Search | `my-iapsnj-notes-search` | FluentCRM notes search with inline tagging |
| Reports | Generate | `my-iapsnj-generate` | **Full current membership** count (renewed + not renewed yet + Lifetime / Honorary); **Renewal** (Renewed for YYYY / Not renewed yet / All), **Membership type**, **Freshly paid** (last 14 days); **Generate** shows the list with **Export CSV**, **Generate Labels** and **Mark selected as card sent**. Replaces Members, Lifetime Members and Freshly Paid (their old URLs redirect here) |
| Settings | Emails | `my-iapsnj-emails` | emails to the member (FluentCart's, our Welcome / Renewal), to the President and the Membership Committee; email design |
| Settings | Shortcodes | `my-iapsnj-shortcodes` | every shortcode with options and copy-ready examples |
| Settings | Config | `my-iapsnj-config` | **Roles** (WordPress role per member type, role when expired), **Product Mapping** (FluentCart variation → member type; checkout links), **Membership Terms** (renewal season, renewal product per type, Join page URL) |
| Settings | Toolkit | `my-iapsnj-toolkit` | **Phone Numbers**, **Names & Addresses**, **CRM Schema**; **PMPro Migration** while PMPro tables exist |
| *(hidden)* | Checkout Builder | `my-iapsnj-checkout` | checkout forms and the form per level; billing address → CRM; notes under Discount Code and Pay by Check; Pay by Check label & instructions |

**Checkout Builder is not in the menu.** The checkouts are built by this
plugin, and a live checkout should not be edited by accident. The screen still
works by URL, and Config → Product Mapping links to it.

### Recording a payment (4.39)

Payments → Record Payment creates the FluentCart order, pays it and fires the
same membership automation as an online payment (one code path,
`fluent_cart/order_paid`). The method decides the labels and the date the term
counts from: a **check** counts from its *deposit date*; **cash (in person)**
and **Venmo** from the *date received*. The reference (check number, receipt
number, Venmo transaction id) is kept on the order, and the order's source is
`manual_check` / `manual_cash` / `manual_venmo` (the orphan report skips all
three). The staff email and the order log name the method. All three are
FluentCart's offline method underneath; `payment_method_type` on the
transaction and `_my_iapsnj_pay_method` on the order say which.

Choosing a product shows its price as the **Total**; auto-renewing
(subscription) products are not offered, since a manual payment is always a
one-time order. For an **Associate** product a **Family discount** checkbox
records the order at the family price (Config → Membership Terms → *Family
discount price*, default $30) with a "Family discount: $50.00 → $30.00" line in
the order note (4.45).

### Reports → Generate (4.44)

Reads FluentCRM with the same "current" rule as the Active tab
(`My_IAPSNJ_Members::active_sql()`, grace period included), so a member whose
term ends Dec 31 stays in the membership until that day passes. The top of the
page counts the **full current membership** and its three parts, which always
add up:

| Part | Rule |
|---|---|
| **Renewed for YYYY** | not Lifetime / Honorary, `paid_through` ≥ `YYYY-12-31` |
| **Not renewed yet** | not Lifetime / Honorary, `paid_through` < `YYYY-12-31` (the previous dues year) |
| **Lifetime & Honorary** | never renew; no `paid_through` |

YYYY is the year a payment made today pays through
(`My_IAPSNJ_Dates::membership_term()` with the renewal cutover): 2027 from the
2026 cutover (Oct 1) until Sep 30, 2027, then 2028.

Filters, then **Generate**: *Renewal* (Renewed for YYYY / Not renewed yet /
All; Lifetime and Honorary only appear under All), *Membership type*
(Regular, Associate, Lifetime, Honorary; all ticked = no type filter), and
*Freshly paid* (a membership payment applied in the last 14 days,
`My_IAPSNJ_Freshly_Paid::DAYS`: the order's `_my_iapsnj_applied` meta, so a
check entered today counts today; refunded orders do not). The list shows
500 rows at most; the downloads have every member.

**Export CSV** (`wp_ajax_my_iapsnj_member_report_csv`) and **Generate Labels**
(`…_member_report_labels`, an Avery 5160 PDF, 30 per sheet, written by
`My_IAPSNJ_Label_Pdf` with no library; members with no street address are
left off the labels, the page says how many) need the admin nonce and
`manage_options`. File names carry the selections and the date and time (site
time): `iapsnj-members-regular-associate-renewed-for-2027-20261204-1530.csv`,
`iapsnj-labels-…pdf`; `all-types`, `all-renewals`, `not-renewed-yet`, and
`freshly-paid-14d` when that filter is on. CSV dates are mm/dd/yyyy and the
Zip is written as a text cell (`="07102"`) so Excel keeps the leading zero.

**Card sent:** tick members of the list and press *Mark selected as card sent*
to add the tag `YYYYcards` (the current year, e.g. `2026cards`, titled "2026
Cards"; created on first use, or an existing tag with that slug is used) to
their FluentCRM contacts, so the mailing of membership cards can be tracked.
Only members of the list being viewed (same filters) can be tagged, and the
screen never removes the tag (do that in FluentCRM). The Card column and the
CSV read it. The tag changes every Jan 1 (new year, new tag), so card status
starts over each year. The write is `wp_ajax_my_iapsnj_member_report_tag_cards`
(nonce + `manage_options`).

### Member lists (4.12)

The **Active** and **Lapsed** tabs of **Membership → Overview** list FluentCRM
contacts that have a `member_type`, split by the same rule as the daily expiry
job (`My_IAPSNJ_Schema::is_active_state()`; the cutoff is today minus the grace
period). Each list has views per member type, search (name, email, member
number), filters (Active: not yet paid for next year, lapses within N days, comped;
Lapsed: paid-through year or no date, lapsed in the last N days), sorting by
name, member type and paid through, 25–200 rows per page, and
**Export CSV** of the current filter (`wp_ajax_my_iapsnj_members_csv`, admins
only; cells are formula-safe). Rows link to the CRM contact, the WordPress user
and the last membership order.

The Lapsed page also shows **data checks**: paid_through not `YYYY-MM-DD`,
Member-Active tag on a contact with no member type, lapsed members still
tagged Member-Active, and a Lifetime/Honorary tag without the matching type. A paid_through that is not strictly
`YYYY-MM-DD` counts as lapsed in the list and is flagged there; fix it in the CRM.

Legacy slugs (`fcrm-wp-sync*`, `my-iapsnj-mismatches`, `my-iapsnj-pmp`)
redirect. My IAPSNJ sits in the admin sidebar just below FluentHub (or below
Dashboard when FluentHub is not installed); no other menu is moved.

## Shortcodes

The list below is also on **My IAPSNJ → Settings → Shortcodes**, with every option and copy-ready examples. It is generated from `My_IAPSNJ_Shortcodes::catalog()`: add an entry there when you add a shortcode.

`[iapsnj_change_password button="Update Password"]` — "Change My Password" form
for the logged-in member: new password typed twice, a strength meter (WordPress's
zxcvbn), a show / hide eye on each field. Saves through AJAX
(`wp_ajax_my_iapsnj_change_password`, members only, nonce-checked), requires 8+
characters and a password different from the current one, keeps the member
signed in on this device and sends WordPress's "password changed" email.
Visitors see a log-in link. WordPress account only; nothing is written to the CRM.

`[iapsnj_my_membership button="Renew Now" regular_url="" associate_url=""]`
— "My Membership" bar (full width of its column) for the logged-in member, read from their CRM contact:
Membership Role (`member_type`, plus a staff / admin WordPress role such as Administrator when the account has one), Member Since (`join_date`), Expiration Date
(`paid_through`; Lifetime reads LIFETIME, Honorary NO EXPIRATION), Active /
Inactive (the same test as the daily expiry job, grace days included) and Member
Number. **Renew Now** appears when the membership has lapsed, or once the
**Renewal season starts** date (Settings → Config → Membership Terms, MM-DD) has passed
and a payment today would carry the member further than their `paid_through`
(a member paid through Dec 31 of this year sees it from the start date; one who
renewed after it waits for next year's). Never for Lifetime / Honorary. It links to `regular_url` /
`associate_url` for the member's type, else to the renewal product set in Settings →
Config → Membership Terms (variation ids differ between sites, so prefer that setting
or pass the URLs per site).

`[iapsnj_directory per_page="24" photo_meta="headshot"]` — members-only directory of
**active** members (the Active Membership rule): cards with headshot (silhouette
when missing), name, member type, member since, department, rank and email /
phone icons (`mailto:` / `tel:`). A **Search by name** box on top finds members as
the person types (every word must be in the first or last name, so "jo sm" finds
John Smith; two characters or more; the cards, count and paging update in place,
through a members-only wp-ajax call). Filters, as a plain GET form so a filtered
page can be bookmarked (the search box too; without scripts the Filter button
does the same with a page load): membership type (Regular, Associate, Lifetime, and Honorary
while there is an active Honorary member), department, rank (the values present
among active members), join date range, retired Yes / No (retired = a retirement date on the contact, or
Lifetime). Visible to administrators and logged-in members whose own membership
is active; nobody else. The headshot is the user meta named by `photo_meta` (an
image URL or an attachment id), or the `my_iapsnj/directory_photo_url` filter.

`[iapsnj_edit_profile button="Save Changes"]` — "Edit Profile" form for the
logged-in member, written straight to their FluentCRM contact (the WordPress
account's role follows). It shows name, cell phone, address
and the fields of the Checkout Builder form for the member's level (so the same
labels, dropdown lists, "Other (not listed)", conditional fields and validation
as the checkout), every one filled with what is on file. Dropdown lists are
never empty (Checkout Builder list → ACF choices → values in the CRM → built-in
list) and a value on file that the list lacks stays selectable. Emptying a field
clears it. Email, member type, paid-through, member number and join date are not
editable. FluentCart's own customer and saved-address records are not updated.

State is a dropdown of full US state names (an address elsewhere uses "State
not listed? Add it here"); the Department list is FluentCRM's Companies module and
saving makes the chosen company the contact's primary company (details in
`docs/crm-schema.md`, "Department, rank, state …"); other dropdowns (Rank …) offer
the CRM field's own options.

**Photo.** A file field at the top. On save (`My_IAPSNJ_Headshot`) the photo is
checked (JPG / PNG / WebP, under 10 MB or the server's limit, at least 150 px, not
a disguised file), turned upright from its camera orientation, cropped to a centred
square, shrunk to 400 px and re-saved as a JPEG at quality 82 (a few dozen KB, location
data gone; transparency becomes white), stored in the Media Library under
`uploads/iapsnj-headshots/`, and its address written to the contact's **avatar**
(FluentCRM's own contact photo, so it also shows in the CRM). Replacing or removing a
photo deletes the old file; a photo is only stored once every field has validated, and
is dropped again if the CRM write fails. The directory shows it. Only photos stored
here are used: a Gravatar or another address in the avatar field is ignored (and left
alone by *Remove my photo*).

`[iapsnj_renew_link text="Renew my membership" join_text="Join IAPSNJ" class="button"]`
— renewal checkout link for the logged-in member (product per member type in
Settings → Config → Membership Terms), Join page link for visitors, nothing for Lifetime / Honorary.

## Pricing Table block

The Join page's plan cards are the **Pricing Table** block (`sfx/pricing-table`,
Widgets category), built in `includes/class-pricing-table.php` with
`public/css/pricing-table.css` (colours are variables at the top) and
`public/js/pricing-table-editor.js` (no build step). It replaces the Code
Snippets version and keeps the block name and attributes, so pages need no
re-saving. **Deactivate the snippet when you update the plugin**: while the
snippet is active it has registered the block first and the plugin steps aside.

Each plan can carry a **second option** under its button: type the line in the
card ("Prefer to pay once? $30 for one year, no auto-renew") and, in the block
sidebar, the link it goes to (empty = plain text, e.g. "One payment, never
expires" on Lifetime). When any plan has one, every plan gets a line of the same
height, so buttons and feature lists stay level.

## WP-CLI

```
wp iapsnj census [--level-map=1:Regular,4:Associate,2:Lifetime,6:Honorary]
wp iapsnj migrate <step|all> [--dry-run] [--level-map=…] [--from-year=2024]
                  [--order-statuses=success] [--order-tz=utc|site]
                  [--address-mode=prefer_recent|prefer_acf|prefer_pmpro|fill_empty]
                  [--limit=200] [--report=file.json]
wp iapsnj export-orders --file=<path>
wp iapsnj verify-logins [--expected=4000]
wp iapsnj reconcile
wp iapsnj crm-schema [--years=2024-2032]
wp iapsnj offline-label --label="Pay by Check" [--instructions="…"]
wp iapsnj phones [--dry-run]
wp iapsnj capitalize [--dry-run]
wp iapsnj member-numbers [--dry-run]
wp iapsnj membership-schema [--apply] [--dir=<path>]
wp iapsnj membership-backfill [--apply] [--dir=<path>] [--level-map=…]
wp iapsnj membership-rollback --file=<path> [--apply]
```

`membership-schema` and `membership-backfill` are a dry run unless `--apply`
is passed. Each run writes a CSV of proposed changes; apply also writes a
rollback JSON. Schema apply exports `expiration_date` and
`legacy_pmpro_level` before removing them. These commands do not run on
plugin update.

Steps: `census`, `link_subscribers`, `consolidate_addresses`,
`backfill_year_tags`, `migrate_comped`, `set_member_state`, `verify_logins`,
`reconciliation`. See `docs/migration-runbook.md`.

## REST API (`my-iapsnj/v1`, `manage_options`)

| Method | Route |
|---|---|
| GET | `/status`, `/summary`, `/pending-checks` |
| POST | `/checks/mark-paid`, `/checks/record` |
| GET | `/reports/{open-applications|orders-without-application|aging|users-without-contact|contacts-missing-user}` |

## Hooks

Actions: `my_iapsnj/membership_paid($subscriber, $order, $applied)`,
`my_iapsnj/new_member(...)`, `my_iapsnj/membership_refunded(...)`,
`my_iapsnj/application_recorded($row, $cart)`.
Filters: `my_iapsnj/staff_notification($mail, $group, $facts, $order)` (every staff notice, `president` | `committee`), `my_iapsnj/new_member_notification($mail, $subscriber, $order, $applied)` (staff notices for a new member only, kept from ≤ 4.35), `my_iapsnj/member_notification($mail, $kind, $facts, $order)` (the member's Welcome / Renewal email).

FluentCart hooks consumed: `fluent_cart/order_paid`, `fluent_cart/renewal_paid`,
`fluent_cart/order_placed_offline`, `fluent_cart/order_fully_refunded`,
`fluent_cart/should_send_email_notification`; checkout:
`fluent_cart/before_payment_methods` (render),
`fluent_cart/checkout/validate_data`, `fluent_cart/checkout/prepare_other_data`,
`fluent_cart/checkout/form_data_changed`, `fluent_cart/after_receipt_first_time`,
`fluent_cart/checkout_page_name_fields_schema`, `fluent_cart/checkout_renderer/billing_fields`
(CRM → checkout prefill), `fluent_cart/subscription_renewed`; checkout page
(4.16): `fluent_cart/checkout_page_css_classes`,
`fluent_cart/checkout_active_payment_methods`,
`fluent_cart/checkout/before_summary_total`,
`fluent_cart/cart/line_item/before_main_title` / `after_main_title`,
`gettext_fluent-cart`, `wp_ajax(_nopriv)_fluent_cart_place_order` (priority 1),
`fluentcart_loaded` (model `saving` events on Customer, CustomerAddresses,
OrderAddress); WordPress `the_title`, `document_title_parts`.

## Data

Options: `my_iapsnj_settings`, `my_iapsnj_products`, `my_iapsnj_checkout_forms`
(`my_iapsnj_checkout_fields` is the ≤ 4.6 list, kept for a rollback),
`my_iapsnj_data_version`. Table: `{prefix}my_iapsnj_applications`. User meta:
`_my_iapsnj_subscriber_id`. FluentCart order meta: `_my_iapsnj_application`,
`_my_iapsnj_application_applied`, `_my_iapsnj_checkout_form`, `_my_iapsnj_typed_name`, `_my_iapsnj_applied`, `_my_iapsnj_snapshot`,
`_my_iapsnj_source`, `_my_iapsnj_check_number`, `_my_iapsnj_deposit_date`,
`_my_iapsnj_pending_check`, `_my_iapsnj_refunded`, `_my_iapsnj_notified`.
Deactivation deletes nothing.

## Development

```
my-iapsnj.php                     Bootstrap, activation, data migrations
includes/class-schema.php         CRM tags/fields/member types + ensure_crm_schema()
includes/class-crm-fields.php     Membership group, status/tag sync, one-time schema + backfill
includes/class-dates.php          Timezone-safe date helpers (P1-4)
includes/class-membership.php     FluentCart → CRM membership state, notification
includes/class-checkout-fields.php Checkout Builder forms on the FluentCart checkout, renewal link
includes/class-checkout-page.php  Checkout page title, layout, Discount Code wording, notes
includes/class-capitalization.php Name / address capitalisation (checkout, FluentCart, CRM tool)
includes/class-phone.php          Phone number format (checkout, CRM tool)
includes/class-applications.php   Applications table (checkout → paid)
includes/class-checks.php         Pending checks, batch mark paid, record a check
includes/class-reports.php        Orphans, aging, summary
includes/class-member-reports.php Reports → Generate: count, filters, list, CSV, labels, card-sent tag
includes/class-freshly-paid.php   Freshly paid lookup (payments applied in the last N days)
includes/class-label-pdf.php      Avery 5160 label PDF writer (no library)
includes/class-migration.php      PMPro → CRM steps (dry-run, paged)
includes/class-cli.php            wp iapsnj …
includes/class-engine.php         User ↔ contact link, WordPress role from the membership
includes/class-admin.php          Screens + AJAX
includes/class-rest-api.php       REST routes
includes/class-github-updater.php GitHub Releases updater
admin/js/admin.js, admin/css/admin.css
public/css/checkout-fields.css    Front-end styles for the checkout application section
docs/                             Project documentation (not shipped in the zip)
```

No build step. Autoloading maps `My_IAPSNJ_Foo_Bar` → `includes/class-foo-bar.php`.
PHP 7.4 syntax only. Lint: `find . -name '*.php' -not -path './.git/*' -print0 | xargs -0 -n1 php -l`.

### Releases

Bump both the `Version:` header and `MY_IAPSNJ_VERSION` in `my-iapsnj.php`,
merge to `main`; `.github/workflows/release.yml` tags, builds `my-iapsnj.zip`
and publishes the release the updater reads. **4.0.0 removes all PMPro code:
merge it to `main` only as part of the cutover**, after PMPro is deactivated on
production (see `docs/migration-runbook.md`).
