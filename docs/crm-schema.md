# FluentCRM schema (Phase 2)

FluentCRM is the single source of truth for member records. WordPress users
hold credentials and a role only: nothing about a member is copied onto the
user (the Profile Mirror / Profile Sync were retired in 4.35). ACF user fields
are **retired**, not synced.

`wp iapsnj crm-schema` (or My IAPSNJ → Settings → Toolkit → CRM Schema → *Create missing tags &
fields*) creates every tag and custom field below idempotently. Constants live
in `includes/class-schema.php`.

## Tags

| Tag (title) | slug | Set by | Removed by | Purpose |
|---|---|---|---|---|
| `Paid-2024` … `Paid-2031` (one per year, ongoing) | `paid-YYYY` | migration (`backfill_year_tags`), FluentCart `order_paid` | full refund of the order that added it | Year-by-year payment history, queryable |
| `Payment-Pending-Check` | `payment-pending-check` | `order_placed_offline` (check chosen at checkout) | `order_paid` | Treasurer follow-up; Payments → Open Invoices screen |
| `Checkout-Abandoned` | `checkout-abandoned` | email typed at the FluentCart checkout (`checkout/form_data_changed`) | `order_placed_offline`, `order_paid` | Checkout started, no payment — the follow-up list that did not exist before |
| `Honorary` | `honorary` | migration (`migrate_comped`) / admin by hand | admin | Comped; **excluded from every dues automation** |
| `Lifetime` | `lifetime` | migration (`migrate_comped`), Lifetime product paid, daily status reconcile | admin | Comped; **excluded from every dues automation**. This is the tag the plugin manages. The older live tag `lifetime-member` (“Lifetime Member”) also counts as Lifetime when deriving status; the plugin never attaches or removes it. |
| `Deceased` | `deceased` | **manual only** (status or tag; the other is synced) | manual only | Already on the live site (id 17). Reused; never duplicated. Wins over every other status. |
| `Member-Active` | `member-active` | `order_paid` / `renewal_paid`, daily expiry job (`wp iapsnj expire`), Membership → Overview → Lapsed → *Apply now* | daily expiry job when `paid_through` (+ grace days) is past; full refund that leaves the contact lapsed; marking Deceased | **Status**, not history: present while in good standing (or comped). Drives the WordPress role (Settings → Config → Roles) and is the tag to key "membership expired" automations on (Tag Removed). |
| `Former Member` | `former-member` (or an existing tag with that title) | daily expiry / status reconcile when a membership lapses | payment / reactivation | Lapsed member. Kept in step with `member_status` = Inactive. |

Honorary is **never a product**: it is admin-assigned (tag + `member_type`).

## Custom fields

Membership state lives in one FluentCRM group, **Membership**, in this order: `member_number`, `member_type`, `join_date`, `paid_through`, `elo_title`, `member_status`. New plugin fields in that set are created in Membership, not `default`. The group merge and the removal of `expiration_date` / `legacy_pmpro_level` are **not** run on plugin update: use `wp iapsnj membership_schema` (dry run by default).

| Slug | Type | Values | Notes |
|---|---|---|---|
| `member_type` | select-one | `Regular` / `Associate` / `Lifetime` / `Honorary` | **Mandatory.** The exclusion condition for dues campaigns is `member_type` is none of `Lifetime`, `Honorary`. A purchase never lowers the type. Set on payment from the FluentCart product mapping; the daily job reconciles it against the contact's latest paid membership order. Former members with an empty type are filled once from their last PMPro level (`wp iapsnj membership_backfill`). |
| `paid_through` | date (Y-m-d) | e.g. `2027-12-31` | Set from the product (fixed calendar-year date), only ever extended (`max`). **Null for Lifetime and Honorary** — the plugin deletes the value; never a far-future date. This is the renewal expiry. The member portal labels it "Expiration Date". |
| `member_number` | number | the contact's WordPress user ID | **Not editable (4.40).** Always equals the linked WordPress user's ID: set when a contact is linked to a user, restored whenever the contact or its custom fields are saved, and rechecked by the daily job (`wp iapsnj member-numbers [--dry-run]`). Comparisons are BINARY so a collation clash cannot make the backfill report 0. Failures are logged. The editor input is disabled in FluentCRM. Numbers that differed (the old ACF `MemberNum`) are kept in the `my_iapsnj_member_number_legacy` option. Contacts with no WordPress user have none until linked. Printed on the memo line of checks; shown in Payments → Open Invoices. |
| `member_status` | select-one | `Active` / `Inactive` / `Lifetime` / `Deceased` | Derived from tags + `paid_through` + `member_type`, with Deceased winning. See *Member Status* below. |
| `elo_title` | text | | Kept in the Membership group. Confirm with the client whether it is still used. |
| `join_date` | date | `Y-m-d` | Historical ACF value is never overwritten. When empty, set from the earliest `pmpro_memberships_users.startdate`, else the earliest successful `pmpro_membership_orders.timestamp`, else the first paid FluentCart membership order, else the payment being applied. PMPro DATETIME columns are filtered with `IS NOT NULL AND col > '1000-01-01'` (never compared with `''`). Filled whenever empty, including on a renewal. M/D/YYYY values are normalised to Y-m-d. |
| `department` | text (or select-one, see below) | | Required on the checkout application (dropdown options set in the (hidden) Checkout Builder). |
| `iapsnj_rank` | select-one | | The CRM's own Rank dropdown; its option list is what the checkout and profile offer (4.29). Earlier versions wrote a duplicate text field `rank_level`: the 4.29 upgrade copies its values here (see *Slugs the plugin once wrote*). |
| `legacy_pmpro_level` | — | | **Retired.** Empty on every contact. `wp iapsnj membership_schema --apply` exports any values, then removes the definition and meta. The plugin no longer creates this field. |
| `retirement_date` | date | | Created by `crm-schema`; filled from the checkout application. |
| `union_affiliation`, `union_position` | text | | Checkout application (shown by default since 4.3.0). |
| `marital_status` | select-one | Single / Married / Divorced / Widowed / Separated | Checkout application. |
| `spouse` | text | | Checkout application and profile (4.29; was `spouse_name`). |
| `armed_services` | checkbox | Army, Air Force, Coast Guard, Marines, Navy, n/a | "Veteran Status": a dropdown on the checkout application and profile (4.29; was `armed_service`; a dropdown of branches since 4.33, before that a "Yes" tick box); stored as an array (`["Army"]`) like every FluentCRM checkbox field. An existing CRM field keeps its own options; a field created with only `Yes` should be given the branches in FluentCRM → Custom Fields. |
| `explain_your_ancestry` | textarea | | Checkout application and profile (4.29). |
| `additional_information` | textarea | | Checkout application. |
| `company_name`, `company_title`, `company_type` | text | | Associate members' employer; checkout application. Created by `crm-schema` if missing. |
| `referred_by` | text | | Created by `crm-schema`; filled from the checkout application. |
| `expiration_date` | — | | **Retired.** Not tied to renewal (`paid_through` is). Export every value, then remove with `wp iapsnj membership_schema --apply`. |
| `admin_notes` | textarea | **retire** → use FluentCRM Notes | Already searchable via Notes Search |

Default FluentCRM fields used: `first_name`, `last_name`, `email`, `phone`,
`address_line_1`, `address_line_2`, `city`, `state`, `postal_code`, `country`,
`date_of_birth`, `prefix`.

`department` and `rank_level` were mapped as *select* in the ACF era. Keep them
`select-one` in FluentCRM only if the option list is maintained there; the
checkout dropdown (the hidden Checkout Builder) is the
real constraint (non-submittable placeholder, no "N/A"). Its option lists are
imported from the ACF choices / existing CRM values (`docs/checkout-fields.md`).

## The 32 ACF-era fields — decision per field

Source: `class-field-mapper.php::seed_default_mappings()` in 3.0.0 (29 ACF
fields + first/last/email). ✔ = migrate to CRM field, 🏷 = becomes a tag,
✖ = retire. "Already in CRM" means the pre-4.0 sync created the custom field
and populated it — the data is there; only the ACF side is dropped.

| ACF field | Decision | CRM target | Reason |
|---|---|---|---|
| first_name / last_name / user_email | ✔ | default fields | core identity |
| MemberNum | ✔ → replaced | `member_number` | from 4.40 it is the WordPress user ID, not the ACF value; used on checks |
| member_status | ✔ | `member_status` | kept; from 4.53 it follows Member-Active / Former Member / Lifetime / Deceased (see *Member Status*) |
| join_date | ✔ | `join_date` | already in CRM |
| expiration_date | ✔ → replaced | `paid_through` | derived from PMPro end date / orders, then owned by FluentCart; the CRM field is retired by `membership_schema` |
| last_payment_date | 🏷 | `Paid-YYYY` | year granularity is what the client actually asks for |
| primary_phone | ✔ | `phone` | |
| alternate_phone | ✔ | pmpro_b* (7 keys) | ✔ merged then ✖ | address fields | consolidated by migration; PMPro meta is transaction history, never written |
| address / address2 / city / state / zip_code | ✔ | address fields | |
| department | ✔ | `department` | required on join form |
| rank_level | ✔ | `iapsnj_rank` | |
| work_phone | ✔ | retirement_date | ✔ | `retirement_date` | |
| union_affiliation / union_position | ✔ | same slugs | on the checkout (client: "all of them", 2026-09-24) |
| date_of_birth | ✔ | `date_of_birth` | |
| marital_status / spouse_name | ✔ | `marital_status` / `spouse` | on the checkout |
| armed_service | ✔ | `armed_services` | on the checkout |
| additional_information | ✔ | `additional_information` | on the checkout |
| company_name / company_title / company_type | ✔ | same slugs | Associate-member employer data; on the checkout |
| admin_notes | ✖ | FluentCRM Notes | notes are first-class in the CRM |
| referred_by | ✔ | `referred_by` | on the checkout |
| elo_title | ✔ (hidden) | `elo_title` | checkout field exists, off by default — **confirm** meaning with the client |

Retire decision (2026-09-24): the client wants every field of the old
onboarding form on the checkout, so only `admin_notes` is retired. `elo_title`
is kept but hidden until its meaning is confirmed. Any field can still be
hidden from the (hidden) Checkout Builder.

## WordPress user: link and role (4.35)

Until 4.34 a *Profile Mirror* copied a configurable list of CRM fields (name,
email, member number / type / expiry, phone, address, department, rank) into
the user's meta in the ACF-era keys, run from *Profile Sync*. Members now edit
their contact directly ([iapsnj_edit_profile]) and nothing reads those copies,
so both screens, the REST routes (`/fields`, `/mappings`, `/bulk-sync`) and the
saved map were removed; data version 18 deletes the option
`my_iapsnj_field_mappings`, `my_iapsnj_last_bulk_sync`, the field-list caches
and the three mirror switches. The copies already in user meta stay where they
are (they can be deleted with the ACF user fields). A WordPress user's name and
email are therefore no longer updated from the CRM: change them in both places.

What remains of `My_IAPSNJ_Engine`:

* the **link** between a user and its contact: `subscriber.user_id`, cached in
  user meta `_my_iapsnj_subscriber_id`; a new user is linked to the contact with
  the same email, and a deleted user unlinks its contact (never deletes it);
* the **WordPress role** (Settings → Config → *Roles*):
  `member_type` → role slug, and a "when expired" role. It is applied on every
  CRM contact save, at the end of each paid / check-placed order and refund,
  by the daily expiry job (Membership → Overview → Lapsed → *Apply now* brings every
  account up to date) and when a new user is linked. New users are created as
  Subscriber and get the mapped role in the same request. Guard rails: the
  administrator role is never assignable, and a user whose current roles
  include anything other than a mapped role or Subscriber (editors, staff) is
  never changed. Unmapped types are skipped.

**Expiration** (4.6.0): a membership is *active* while `paid_through` plus
the grace period (Membership → Overview → Lapsed, default 0 days) is today or later, or the
type is Lifetime / Honorary. WP-Cron runs `My_IAPSNJ_Membership::run_expirations()`
daily at 00:30 site time (`my_iapsnj_daily`; also `wp iapsnj expire` and
Membership → Overview → Lapsed → Expirations → Preview / Apply now): lapsed contacts lose
`Member-Active` and drop to the *when expired* role (default Subscriber);
contacts in good standing that lack the tag (migrated members, manual CRM
edits) get it and their mapped role. Staff roles are never touched. A
payment reactivates immediately (`reconcile_contact()` runs inside
`order_paid`, and after a full refund; a refund that leaves the contact with
no member type removes `Member-Active` and moves a managed member role to the
*when expired* role). `Paid-YYYY` tags are never removed.
Action `my_iapsnj/membership_expired` fires per lapsed contact.

## Member Status (4.53)

`member_status` is kept in step with the managed tags. Daily reconcile (`my_iapsnj_daily`) and `wp iapsnj membership_backfill` derive it as follows. **Deceased wins.**

| Condition | `member_status` | Tags |
|---|---|---|
| Status Deceased **or** tag Deceased | Deceased | Deceased on; Member-Active off. Former Member is left as it is. |
| `member_type` Lifetime **or** tag Lifetime | Lifetime | Lifetime + Member-Active; Former Member off. Never expires. |
| In good standing (`paid_through` + grace, or Honorary) | Active | Member-Active on; Former Member off. A leftover Member-Active tag does not keep a lapsed member Active. |
| Lapsed member, or tag Former Member | Inactive | Former Member on; Member-Active off. |
| No `member_type` and no Former Member / Lifetime / Deceased tag | *(cleared)* | Member-Active, Former Member, and `lifetime` come off. A full refund of a first payment takes this path. |

Paid / renewal (`order_paid`) sets Active (or Lifetime for a Lifetime product) and keeps Member-Active as before, unless the contact is Deceased. Lapse (daily expiry) sets Inactive and adds Former Member. Setting Deceased by hand on the status **or** the tag writes the other. Automation never overwrites Deceased and never reactivates or expires those contacts.

Good standing uses the same grace rule as the expiry job: `paid_through` on or after today minus `expiry_grace_days` (`My_IAPSNJ_Schema::is_active_state()`). The one-time `membership_backfill` does **not** expire anyone: a contact still tagged Member-Active whose derived status is Inactive is listed in the CSV as `left to expiry job` and is left for the daily expiry job. Former Member contacts without Member-Active are still set to Inactive.

Honorary has no status of its own: a living Honorary member is Active.

## PMPro level → member type (former-member backfill)

Used only when `member_type` is empty and the contact has no paid FluentCart membership order. Built-in map (live PMPro levels): `1:Regular` (Regular Member), `2:Lifetime` (Lifetime Member, LEO retirees only), `4:Associate` (Associate Member), `6:Honorary`. `--level-map` overrides individual ids. Any other level id is **unmapped**: the CSV flags it and the type is left empty.

## One-time WP-CLI (dry run by default)

```
wp iapsnj membership_schema [--dir=…]
wp iapsnj membership_schema --apply [--dir=…]
wp iapsnj membership_backfill [--dir=…] [--level-map=…]
wp iapsnj membership_backfill --apply [--dir=…] [--level-map=…]
wp iapsnj membership_rollback --file=…/schema-rollback.json --apply
wp iapsnj membership_rollback --file=…/backfill-rollback.json --apply
```

Each dry run writes a CSV of every proposed change. Schema apply exports `expiration_date` and `legacy_pmpro_level` (contact id, email, value) **before** removing them. Apply writes a rollback JSON of prior values. Backfills write custom fields (and, on apply, status tags) with direct table writes so FluentCRM automations and emails do not fire.

Expiration dates: every payment covers one year. Paid before the cutover
(default Oct 1) it is paid through **Dec 31 of the payment year**; on/after
it, Dec 31 of the next year. So every membership lapses on
Jan 1 (the daily run of Jan 1 removes the tag / role for anyone without
`Paid-{new year}`), which is exactly the January renewal cycle. See the known
gap with subscription anniversary billing below.

## Products → membership state (FluentCart)

Configured in My IAPSNJ → Settings → Config → Product Mapping (option `my_iapsnj_products`).
Products carry **no year**: a product only says which member type it grants,
and every payment covers one year. Annual products are FluentCart yearly
subscriptions (auto-renew); Lifetime is one-time. There is no Multi-Year
product (removed in 4.15).

| Product | Price | member_type | Billing |
|---|---|---|---|
| Regular Membership | $30 | Regular | yearly subscription |
| Associate Membership | $50 | Associate | yearly subscription |
| Lifetime Membership | $300 | Lifetime | one-time |

**Term rule** (`My_IAPSNJ_Dates::membership_term`, cutover in Settings → Config → Membership Terms,
default `10-01`): the payment date decides the term, not the product.

| Paid on | Term |
|---|---|
| 2026-09-24 | through 2026-12-31, `Paid-2026` |
| 2026-10-01 or later | through 2027-12-31, `Paid-2027` |

For checks the deposit date is the payment date. Subscription renewal orders
(type `renewal`, hook `fluent_cart/renewal_paid`) go through the same rule on
their own payment date. The former "Catch-Up" product is unnecessary: a
payment before the cutover simply buys the current year.

Rules applied on `order_paid` / `renewal_paid`:

* `paid_through` = max(existing, computed) — never shortened.
* `member_type` = the higher of existing and product (Honorary/Lifetime stay).
* Lifetime → `paid_through` deleted, `Lifetime` tag added.
* `Payment-Pending-Check` and `Checkout-Abandoned` removed.
* Full refund reverses only what that order added (snapshot on the order).

**Known gap with subscriptions:** FluentCart charges the renewal on the
purchase anniversary. A member who joins on March 1 is paid through Dec 31 and
charged again on March 1 of the next year, so on paper `paid_through` is past
from Jan 1 to Mar 1 while the subscription is active. Only Oct–Dec joiners line
up with Dec 31. Decision pending with the client: treat an active subscription
as in good standing, move the next billing date to Jan 1 in FluentCart, or use
one-time products with the January renewal campaign.

## Department, rank, state, and slugs the plugin once wrote (4.29)

* **Department is FluentCRM's Companies module** (the CRM labels it
  "Departments"): a contact's *primary company* is their department. The
  checkout and the profile list the companies as the Department dropdown (the
  `department` custom field's own options when the module is off), prefill from
  the primary company, and on save make the chosen company the primary one
  (replacing the previous) and keep the `department` custom field in step.
  A department typed under "Other (not listed)" **creates the company** (the
  member is expected to look the list up first), unless a company with that
  name exists, in which case it is reused whatever the capitals ("newark pd" is
  "Newark PD"): the typed name is trimmed and its spaces collapsed, nothing else
  is changed.
  **Close matches are proposed first (4.30).** A new department (or rank) that is
  the same as a listed one apart from capitals and punctuation ("newark p.d.") is
  simply that option. One that closely matches a listed one (same apart from
  filler words police / department / dept / pd / the / of / and, or contained in
  it, or a letter or two off, a swap of neighbours counting as one) gets a
  "Did you mean …?" box under the text as it is typed, with a button per listed
  match and "No, mine is different". The server checks again on submit and
  refuses an unconfirmed close match, naming the listed one, so a form sent
  without the script cannot slip a near-duplicate in (it can only choose the
  listed one). Rules: `My_IAPSNJ_Similar` (PHP) and `public/js/similar-options.js`
  (the same rules in the browser; lengths and edits are counted in characters on both sides, so accented names such as "San Germán" behave the same in each).
* **Dropdown lists come from the CRM**: a row writing to a select-one custom
  field (Rank, Marital status …) offers that field's own option list; a field
  with no list keeps the list set in the Checkout Builder.
* **State is the full name** ("New Jersey"): a dropdown on the profile (59 US
  states, DC, territories and APO / FPO / DPO, with "State not listed? Add it
  here" for another country's region). Every plugin write to a contact turns a
  US code into the name (`My_IAPSNJ_Capitalization::state()`), and the upgrade
  converted the codes already in the CRM (US or blank country only). FluentCart
  keeps its own codes.
* **Slugs the plugin once wrote** (`rank_level`, `spouse_name`,
  `armed_service`) duplicated fields the CRM already had. The 4.29 upgrade
  points the Checkout Builder rows at `iapsnj_rank`,
  `spouse`, `armed_services`, and copies the values collected so far into them
  where those are empty. The old fields are left in place: delete them in
  FluentCRM once you have looked.
