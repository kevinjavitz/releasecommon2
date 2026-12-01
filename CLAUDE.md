# CLAUDE.md — releasecommon2 (SalesIgniter_Common)

Shared utilities for the Sales Igniter Magento extensions, and the CLI commands registered in `etc/di.xml`:
`uninstallRental` (`Console/Command/UninstallRentalUseWithCaution.php` — **retired in 1.2.56: deletes
nothing**, prints the `module:uninstall` command and exits 1), `removeAttributes`, `restoreAttributes`.
`CreateProductsCommand` defines no `execute()` and inherits Symfony's; `RunTestCommand` is commented out.

**1.2.54 is the minimum for Magento 2.4.9**: below it every `bin/magento` call fatals under Symfony Console 7.
Owns no database tables (`Setup/` is legacy-style but creates nothing). Default branch `master`.

## Shared code for the other extensions (1.2.57, RFQ Phase 0)

Moved here from releaserental2 so a module that must not require rental (Sales Igniter Request for
Quote, `salesigniter/releaserfq2`) can use it. releaserental2 keeps a thin subclass under every old
class name, so its own code, add-ons and generated interceptors are unaffected.

| Here | What | Used by |
|---|---|---|
| `Model/License/{Products,Client,AccountLink,Manager}` | the EDD licence client; `Manager` takes `$configPath` / `$flagCode` constructor arguments (defaults: rental's `salesigniter_rental/license/key` and `salesigniter_rental_license`) | rental (subclasses), RFQ (virtual type with its own path and flag) |
| `Model/Config/Backend/LicenseKey`, `Model/Config/Comment/LicenseKey`, `Block/System/Config/Form/Field/LicenseStatus` | the License settings group; the status block takes `$refreshRoute` / `$refreshParams` for its "Check now" link | rental (subclasses), RFQ |
| `Controller/Adminhtml/License/Refresh` | `salesigniter_common/license/refresh/section/<section>`: re-checks the manager registered for that config section in its `managers` di argument | RFQ (rental keeps its own route) |
| `Controller/Adminhtml/License/SiteRole` (1.2.61) | `salesigniter_common/license/siterole/section/<section>/role/<live\|staging>/form_key/<key>`: "Make this the staging / live site"; extends Refresh, so it gets the same `managers` (Magento merges a parent type's di arguments into its children); `etc/adminhtml/di.xml` adds the rental section's | rental, RFQ, Subscriptions |
| `Setup/ModuleRemoval/*` | the `module:uninstall --remove-data` engine (see releaserental2's CLAUDE.md, "Uninstalling") | rental and add-ons (through rental's subclasses), RFQ |
| `Setup/Patch/GrantsResourceAcl` | trait: grant a new ACL resource to roles that allow something matching a LIKE pattern | RFQ (rental keeps its own `GrantsRentalResourceAcl`) |
| `Model/GraphQl/{Authorization,Pagination,DateInput}` | GraphQL helpers: ACL gate for admin/integration tokens (`assert`, `assertAny`, `isAllowed`, `isAllowedAny`), page-size/current-page validation, canonical date input | rental (subclasses; rental's `Authorization` keeps its resource constants and lists), RFQ, subscriptions |
| `Test/Unit/I18n/{PhraseScanner,CsvIntegrityTestCase}` | the i18n checks from rental's `i18n/refresh` branch, as a scanner plus an abstract base a module's `CsvIntegrityTest` extends | RFQ |

`Test/Unit/Setup/ModuleRemoval/{DbSchemaReader,SystemConfigReader}Test` read releaserental2's real
files through the component registrar and skip where rental is not installed. 138 unit tests.

## Live and staging site (1.2.61, released 2026-12-01)

A licence sold as 1 site covers 1 live site and 1 staging site (rentalbookingsoftware.com's si-site-roles, 2026-11-13).
The store labels each address on a licence (live, staging, or local: not counted) and says so in its answers.

| File | What |
|---|---|
| `Model/License/Client` | `call(..., array $extra = [])`: extra POST fields (`si_site_role`, the signed `si_site_role` action's fields) |
| `Model/License/Manager` | keeps `si_site_role`, `si_sites` (live, staging, local, covers_live, covers_staging: ints) and `si_message` (plain text, 500 chars) from any answer that has `si_sites`; an answer without them leaves none. `activate($key, $role)`: the role the admin ticked, else `staging` when the key's live spot is used by another address and the licence covers a staging site. `markSite($role)`: the store's signed `edd_action=si_site_role` (HMAC-SHA256 with the key over `si_site_role:<role>\n<item>\n<url>\n<si_mark>\n<si_versions>\n<ts>`; Magento sends an empty mark and versions); results live, staging, no_key, inactive, busy, not_supported, unreachable, failed. `siteLabel()`, `liveSpotTaken()`, `section()` |
| `Block/System/Config/Form/Field/LicenseStatus` | "This store: Live site" (Staging site, Local copy) with what the licence covers, the button "Make this the staging site" / "Make this the live site" (licence active, covers a staging site), the store's words (`si_message`), and while the key is not active here "This is a staging site" (hidden `si_site_role_shown` + checkbox `si_site_staging`, posted with the settings form; starts ticked when the key's live spot is used elsewhere or Magento is in developer mode, never in default mode) |
| `Model/Config/Backend/LicenseKey` | passes the checkbox to `activate()`; the success message says "as its staging site"; a full key shows the store's own words |
| `Controller/Adminhtml/License/SiteRole`, `etc/adminhtml/di.xml` | the button's route (above) |

A store before si-site-roles sends none of these fields: the panel then looks exactly as in 1.2.60. No change to
rental's, RFQ's or Subscriptions' own `system.xml`. Tests: `ManagerSiteRoleTest`, `SiteRoleTest`,
`LicenseStatusSiteRoleTest`, `LicenseKeyBackendTest` (role). Phrases: 22 in `i18n/en_US.csv`.

## Settings search (1.2.60)

A "Find a setting" box on top of every section of the `salesigniter` config tab (Stores > Configuration: Rental,
Request for Quote, Subscriptions, whatever the store has). It filters the page as the admin types: matching settings
stay, their groups open, the rest hides, the words are marked; it matches labels, comments, tooltips, group names and
setting paths (`license/key`, also the `config_path` a field saves to). "Also in:" links the other Sales Igniter
sections that match, with counts (`?config_search=<term>` pre-fills the box there, then leaves the address).

| File | What |
|---|---|
| `Model/Config/Search/IndexBuilder` | reads the config structure (every section of the tabs in its `tabs` di argument, default `['salesigniter']`) into `{sections: [{id, label, url, groups, fields}]}`; fields carry path, label, comment, tooltip, hint, `config_path` and their `depends` as DOM ids. `sectionIds()` is cheap (no fields); `build()` once per page. Comment models and tooltip blocks are skipped (they may call licence servers) |
| `Block/Adminhtml/System/Config/Search` + `templates/system/config/search.phtml` | the box, only on searchable sections; the index goes in a `<script type="application/json">` (no `<` or `>` survives), the section on screen without its words (read from the page) |
| `view/adminhtml/web/js/config-search.js`, `css/config-search.css` | the filter. Every change it makes is a class or a `<mark>` it removes again: Esc / the clear button put the form back byte for byte. Groups it opens are closed again in the saved state on Save Config (a group the admin opened by hand stays open). A match hidden by a `depends` shows its visible master with "Change this to show N more matching settings." Min 2 characters, words in any order, accents ignored |
| `etc/` | nothing: the layout handle `adminhtml_system_config_edit` adds the block on every config page and it renders nothing outside the tab |

Core's header search (`Magento\Backend\Model\Search\Config`) only finds labels and jumps to a group; this one
filters in the page. Not a GraphQL/REST feature. Translations: 13 phrases in `i18n/en_US.csv`.

Tests: `Test/Unit/Model/Config/Search/IndexBuilderTest` and `Test/Unit/Block/Adminhtml/System/Config/SearchTest`;
the browser test `Test/E2e/config-search.e2e.js` (37 stages: typing, counts and live region, path search,
dependencies, Enter, Use system value, Save Config guard, Esc/clear restore, empty state, the "Also in" link
landing pre-filled, website scope, no box on other sections, no browser errors). It makes one throwaway admin user
(`Test/E2e/config-search-fixtures.php`, random password, deleted at the end) and saves nothing. Run it on the
database clone through releaserental2's `run-on-clone.php` (command in the file's header), under
`~/.local/bin/heavy` + `test-slot`, or against a running dev site with `MAGE_BASE_URL=https://<site>.ddev.site`.

## Tests

```bash
timeout 900 ddev exec php -d memory_limit=2G vendor/bin/phpunit -c .claude/phpunit-unit.xml extensions/salesigniter/releasecommon2/Test/Unit
timeout 900 ddev exec php -d memory_limit=2G vendor/bin/phpunit -c .claude/phpunit-unit.xml extensions/salesigniter/releasecommon2/SubModules
```

The site's capped config (Magento's `dev/tests/unit/phpunit.xml.dist` sets memory_limit=-1). 138 unit tests in
1.2.57; 398 in `Test/Unit` and 72 in `SubModules/*/Test/Unit` in 1.2.58 (403 in `Test/Unit` with 1.2.59's
command fix; 434 with 1.2.60's settings search; 457 with 1.2.61's live and staging site), no database. The sub-module tests skip
where their gateway is not installed (magesubscriptions has all five). **Judge by the `OK` / `FAILURES` line, not
the exit status** (configs with the Allure bootstrap end every run with a warning that alone makes the status 1).

`Test/Unit/Architecture/SubModulesCompileSafeTest` guards `setup:di:compile` on stores without a gateway or
without an optional core module such as Magento_InstantPurchase: see `.claude/rules/offsession.md`, "Gateway
sub-modules".

There are no integration tests. Nothing in this module talks to the database except through EAV setup
objects it is handed, so mocks reach further here than a fixture install would.

## What the commands actually do

- **`salesigniter:Uninstall`** — **retired in 1.2.56. It deletes nothing.** It prints
  `bin/magento module:uninstall --remove-data <modules>` for the Sales Igniter modules this install has
  (from `FullModuleList`, reversed so every add-on comes before what it depends on, then
  `SalesIgniter_Bookingsgrid SalesIgniter_Rental SalesIgniter_Common`), lists any that live in
  `app/code` separately (module:uninstall only takes Composer packages), and exits 1 so a script that
  still calls it stops. `--force` is still accepted and ignored.

  Why it was retired rather than fixed: it passed bare table names to `dropTable()`, so on a prefixed
  database (demo2 is `mgaq_`) it dropped **no** tables while still deleting the attributes, the
  settings and the `setup_module` rows of both Rental and Common; its table list was stale (it named
  `sirental_return` and the long-gone `sirental_inventory_grid`, and missed every table since 1.2.197,
  the 1.2.206 serial tables, the Pro add-ons' tables and the quote/order columns); it dropped
  `sirental_serialnumber_details` with foreign-key checks off, leaving the 1.2.206 foreign keys
  dangling; and it never deleted `patch_list` rows, so a reinstall skipped every data patch. The
  removal now lives where Magento looks for it: each module's `Setup/Uninstall.php`, with the shared
  code in releaserental2's `Setup/ModuleRemoval/` (>= 1.2.206). See releaserental2's CLAUDE.md,
  "Uninstalling".

- **`salesigniter:Remove:Attributes`** — sets `backend_model` and `source_model` to `null` on the rental
  attributes, so `SalesIgniter_Rental` can be disabled without the product grid and product form dying
  on a source model whose class is gone. Writes nothing else and drops nothing; safe. **Kept in
  1.2.56, because the disable procedure (modules off, code still installed) still needs it** - measured
  on a copy of the dev install on 2026-09-24: with the rental modules disabled, every product edit page
  answered 500 (*Cannot instantiate interface SalesIgniter\Rental\Api\FixedRentalDatesRepositoryInterface*,
  from `Attribute::getBackend()`): the classes are still autoloadable, but the interfaces they need only
  have preferences in the disabled module's `di.xml`. **1.2.56 adds `sirent_minmaxhidecalendar`**, which
  the list had always missed; it alone kept the page dead after this command had run, and with it nulled
  the page opens. The add-ons' attributes (waiverdamage's three selects, purchaserentals'
  `sirent_special_price_productid`) did not break it: their source models build without their modules'
  DI. The uninstall no longer uses either command - module:uninstall deletes the attributes.

- **`salesigniter:Restore:Attributes`** — the inverse, and the only place the attribute → model mapping
  is written down (`sirent_minmaxhidecalendar` -> `SirentBackendConfig` added in 1.2.56). Also re-applies `apply_to = 'sirent,bundle'` to the 17 store-hours attributes. The
  two are only safe as a pair: Remove throws the mapping away and Restore is what knows it.
  **1.2.59 (for rental 1.2.214's "Booked by"):** Restore gives `sirent_hotel_mode` its source
  `Sources\BookedBy` (it gave it none, so the Booked by select came back with no choices) and
  `sirent_charge_return_day` its `SirentBackendConfig` + `Sources\ChargeReturnDay`; both commands now cover
  `sirent_charge_return_day`. Each source is set only when the installed rental has the class
  (`rentalClassOrBlank()`): on an older rental `sirent_hotel_mode` is still the Yes/No with no source, and a
  source naming a missing class takes the product form down.

Both skip any attribute this install does not have (`getAttributeId()` first), so they are idempotent
and harmless on a partial install.

## What other modules call

A signature change in any of these breaks another extension with no warning here:

| This module | Used by |
|---|---|
| `Ui\Component\Listing\Column\Order` | releaserental2: `rental_send_listing`, `rental_send_history_listing`, `rental_return_history_listing`, `rental_returns_listing` |
| `Ui\Component\Listing\Column\Product` | releaserental2: `rental_send_history_listing`, `rental_return_history_listing`; releasemaintenance2: `maintenance_automated_listing` |
| `Ui\Component\Listing\Column\Orderincrement` | releaserental2: `reservations_orders_listing` |
| `Model\Source\Product`, `Model\Source\TypeDayToYear` | releasemaintenance2: `Block/Adminhtml/{Ticket,Template,Automated}/Edit/Form.php` |

`Ui\Component\Listing\Column\Type` is not referenced by any ui_component today.

## Known quirks, pinned by tests rather than fixed

- **`Model\Source\TypeDayToYear::getAllOptions()` appends instead of assigning** and never checks whether
  it has already run, so a second call on the same instance returns eight options
  (Day, Week, Month, Year, Day, Week, Month, Year). Nothing shows duplicates today because the source
  model is not shared in DI and each form calls it once. Making it a singleton would surface this.
- **`Model\Source\Product::getAllOptions(false)` returns `null`, not `[]`, when there are no rental
  products** — `$this->_options` was never assigned. Both callers use the default `$withEmpty = true`,
  which is why nobody has hit it.
- **The `<name>backup` key the grid columns write holds the rendered anchor, not the id.** The comment in
  the source says it is a backup of the id, but it is assigned *after* the overwrite. Three grids ship
  this.
- **`Column\Product` catches only `NoSuchEntityException`** where `Column\Order` catches `\Exception`, so
  the two columns in the same grid fail differently.
- **`RemoveAttributeSourceModels` lists `sirent_autoselectstartdate` twice** (53 entries, 52 distinct).
  Harmless — the second write is identical.
- **`Model\Import::setBehavior()` silently ignores an unrecognised behaviour**, so
  `--behavior=anything` runs an APPEND and says nothing. `ImportCommand` is not registered in `di.xml`,
  so this is unreachable from the CLI today.
- **`Helper\Data` takes a `$backendConfig` it never stores** and has no methods. It is dead weight, not a
  bug; left alone.

## The one thing this module is NOT responsible for

The Magento integration-test suite was blocked for months by *"The default website isn't defined"*
during `setup:install`, and these three commands were blamed for it. They are innocent — verified by
constructing all 90 registered CLI commands against a database with no store tables: only
`SalesIgniter\Rental\Console\Command\MigrateDatesCommand` (releaserental2) fails. See the project
CLAUDE.md, "The integration test suite".
