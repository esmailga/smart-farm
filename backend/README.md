# Smart Farm backend

Laravel 13 application: web app (Inertia + React), Filament admin panels, API and (later) the mobile sync API.
See the [root README](../README.md) for setup and [docs/ARCHITECTURE.md](../docs/ARCHITECTURE.md) for the design.

## Code layout

```
app/Domains/
  Access/      roles, permissions, AccessManager, base policies
  Billing/     features, packages, add-ons, subscriptions, Entitlements, manual approval
  Farms/       farms, seasons, land units (map hierarchy), plants, grid generator, file import, QR tags
  Reference/   units of measure and UnitConverter
  Reports/     report engine (Report, ReportRegistry, ReportRunner) and report definitions
  Tenancy/     Organization (tenant), Membership, BelongsToOrganization scoping
app/Filament/
  Admin/       platform administration panel (/admin)
  Org/         organization panel (/org/{organization})
resources/js/  React web app (Inertia); the farm map is Pages/Farms/Map.tsx + Components/map/
lang/{ar,en}/  every user-facing string, in both languages
lang/vendor/   Arabic strings Filament is missing upstream
```

## Rules that keep data safe and reports possible

- Tenant-owned models use `BelongsToOrganization`: scoped to the current organization, stamped on create, and creating without an organization throws.
- Synced / reported models use `HasSyncVersion` (global `sync_version_seq`) and `LogsAllActivity`.
- Quantities are stored with `UnitConverter`: the value and unit as entered, plus the value in the canonical unit.
- New UI text goes in **both** `lang/ar` and `lang/en`. The test suite fails on any missing key, placeholder mismatch, untranslated Arabic, or raw key visible on a page.

## Look, phones and language

- **One colour per area** (`App\Support\Filament\AreaColors`): health, water, harvest, stock… each have one colour, the same in every panel's menu and headings and in the web app (sent as the `areaColors` prop, set as `--area`). Buttons stay green, and red, amber and green keep their status meaning.
- **Phones**: panel tables stack into cards (`AppServiceProvider`, `resources/css/panels.css`); web tables use `DataTable`, which does the same. Controls are at least 44px high and fields use 16px text. On a phone the farm map has a panel with tabs (tasks, areas, tools) that can be made taller or folded away.
- **Farm pages** are linked from a side panel on computers (`FarmSideNav`; the map has them in its own panel) and a row of tabs on phones (`FarmTabs`). Pages outside a farm have a side panel with all of the person's farms (`HomeSideNav`), so every page has one on computers, for every role. `FarmNavigation` holds only the pages the person may open. `/dashboard` lists the person's open tasks on all their farms; those who manage tasks also see anyone's that are due. Owners and managers see their farms in figures above them (see Analytics).
- **Tasks the system writes** are kept in both languages (`tasks.texts`), and read in the reader's. Pass `'text' => fn () => ['title' => __(…), 'description' => …]` to `TaskBoard::create`. Text people type stays as typed.
- Numbers use Western digits in both languages: `Locales::numbers()`.

## Face ID and fingerprint sign-in

- Passkeys, through `laravel/passkeys` (its routes save, remove and sign in) and `@laravel/passkeys` in the browser. The phone's own sheet is always used; the server only holds a public key (`passkeys`).
- After a password sign-in, on `/login` or a panel's page, `PasskeyOffer` sends people to `/passkeys/offer`. A phone whose password manager just filled in the password can save the passkey by itself there (`saveAutomatically`, iOS 18 and Android); otherwise the page asks, with "Not now" kept for 7 days. A cookie per person remembers the answer, because phones are shared.
- `/account/passkeys` lists the saved phones and removes them. It asks for the password again when it was not given in the last 3 hours (`password.confirm`).
- Passkeys belong to the domain in `APP_URL`, which must be the https address people open. Changing the domain means everyone saves theirs again. See `config/passkeys.php` for more than one address, and set `PASSKEYS_USER_HANDLE_SECRET` before changing `APP_KEY`.
- `Tests\Support\FakePhone` answers like a phone in tests. In Chrome, DevTools > WebAuthn has a virtual one.

## Farm map (Phase 1)

- Web app: `/farms` lists the farms you can open; `/farms/{farm}/map` is the map (MapLibre GL + terra-draw). Plant cards are at `/farms/{farm}/plants/{plant}`, printable QR labels at `/farms/{farm}/labels`.
- QR tags encode `/t/{tag_code}`. Keep that address stable: it is printed on labels in the field.
- The map background is satellite only: a raster tile URL in `config/map.php`, changeable through `MAP_SATELLITE_*` in `.env`. Default: Esri World Imagery (needs an ArcGIS account for commercial use before launch).
- Area and length of land units are always computed by PostGIS from the geometry (geodesic, m² and m).
- Bulk placement (grid, import) inserts in chunks without model events and writes one `plants_placed` activity entry per batch.
- Plant limit: a farm is capped only when its package or an add-on sets `limits.max_plants`.

## Blueprints and clients' copies

- What the platform's admins write is a blueprint: crops, varieties, rootstocks, crop calendars, and fertilization and irrigation plans (`plan_blueprints`, with fertilizer doses per tree or per hectare). A client works on its own copy; a client without a copy of a crop or calendar uses the platform's directly.
- `blueprint_links` ties each copy to its source. `base` is the blueprint as the client last settled it, line by line. `App\Domains\Blueprints\Lines\*` reads both sides as the same set of lines; `BlueprintUpdates` compares them, applies what the client takes and notifies.
- When an admin saves a blueprint, `AnnounceBlueprintChange` tells the members who can edit each copy (panel and email). They take or leave each changed line on the Blueprint changes page; undecided lines stay waiting and nothing changes in the copy before that.
- Starting a fertilization plan from a blueprint works out each section's amount from its living trees or area. The client's own water sources, sections, seasons and plan names are never touched.
- Admin panel, Client plans and changes: every copy and every plan clients wrote themselves, compared line by line with the blueprint, read only.
- A new field on crops, calendars or plans that clients should be offered needs a line in the matching `Lines` class.

## When and how much a plan gives

- Plan lines can be for trees of an age (`age_from`, `age_to`: years of the tree's life, year 1 is the first 12 months, see `TreeAge`). Trees without a planting date are in no age line; the plan screen says how many there are. Recalculate amounts on a fertilization plan works them out again from today's trees; lines a person changed are left.
- A fertilizer line with `every_days` is given again that long after the last time while its stage lasts (all year without a stage). Its amount is for one time. Watering lines can give `litres_per_m2` (= mm) instead of litres per tree.
- A section can have a crop, variety and planting date of its own (`land_units.crop_id`, `planted_on`) when its plants are not on the map one by one. Stages, tasks, water need and amounts then follow it.
- `CropCycles` answers where a calendar starts counting: trees' planting dates, a sown section, the season, or the last cut (`CalendarReference::Cut`, for qat; before the first cut, the season start). Ask it instead of querying `plants.planted_at`. Sections with their own start get their own tasks.
- `PlanBlueprintSeeder` holds the starting fertilizer and watering plans with their sources. They come from guides for other countries and are offered to clients from the start; their notes ask for an agronomist's check, and an admin can switch any of them off. Qat has no fertilizer plan: no published rate was found.

## Soil, water and leaf tests

- `lab_tests` holds one sample of soil, irrigation water or leaves (`AnalysisKind`) with its place, date, depth, optional lab name, what was seen in the field and the advice. `lab_test_results` holds one number per measurement, always in the unit of `Measurement::unit()`, with the lab's method where numbers from different methods can't be compared (phosphorus, salinity and others). Tests have no file uploads. All changes go through `LabTests`.
- Low, suitable and high come from `measurement_ranges`, which only the platform's admins fill in (`/admin/measurement-ranges`) for every organization. Nothing is seeded: a number without a range shows no label. A range for the same lab method wins over one for any method, then one for the crop over one for all crops, and a range for one method never labels a number from another or an unknown method.
- The earlier number shown beside a result comes from the same place, depth and method (and crop, for leaves).
- Permissions: `lab_tests.view`, `.collect` (record a sample), `.manage` (enter and change results) and `.review` (write the advice; engineers, doctors and the owner). Changing the sample or a number after the review marks the advice as outdated until it is reviewed again. Tests are in every package, in the org, engineer and doctor panels.
- A test can be asked for before its sample exists (`SampleRequests`), from the tests page or a health case: it has no `sampled_on` yet and a `sampling` task for the chosen people. The task is finished on `/farms/{farm}/samples/{test}` by recording the date, depth and up to 60 spots on the map; a worker opens only the samples they were given and never the results. Cancelling the request cancels the task.
- `LabTestUpdated` tells whoever asked and the case's doctor when the sample is taken, the first results arrive and the advice is written; people with `lab_tests.review` on the farm hear about results (the owner only when nobody else reviews). A request with nobody assigned goes to those who assign tasks.
- **Suggested amounts** (`AmountSuggestions`, Engineer or Doctor add-on): the platform's ranges can carry a percentage to add when low and to reduce when high. Reviewing a soil or leaf test suggests a new amount for each active plan line whose fertilizer contains the nutrient (`InventoryItem::NUTRIENTS`), only for the tested area and areas inside it. A person who can change the plan accepts or leaves each one on the test's page; the percentage applies to what the plan says at that moment. No amount is suggested when one product adds a nutrient that is low and one that is high. A blueprint update says when the farm's amount came from a test.
- **Salt** (`SalinityAdvice`): an irrigation plan shows high salinity from the latest soil and water tests and, when the platform has a range for the saturated paste method, the share of water to drain below the roots, ECw / (5 × ECe − ECw) from FAO Irrigation and Drainage Paper 29.
- **On the map** (`TestMap`, `/farms/{farm}/map/tests`): colours areas by the latest soil or leaf number of one measurement. An untested area takes the number of the closest area above it, or of the whole farm. Water tests belong to a source, not an area, so they are not on the map.
- **Over time** (`LabTests::history`): a test's page charts each measurement that has at least two numbers from the same place, depth and lab method.
- **Overdue** (`OverdueTests`): the platform sets how many months each kind of test stays current, for every crop or one (`test_intervals`, no defaults). The tests list shows places past that time and requested samples past their date. A newer test of an area around the place, or an open request for it, stops the reminder; a place never tested is not listed. The time follows what grows in the place now (trees on the map or the crop sown on the section), so leaf tests of a replaced crop are not listed.
- **Same nutrient twice** (`NutrientOverlap`): a draft prescription and a fertilization plan warn about each other when they add the same nutrient to the same area and crop. A finished prescription counts for 60 days.
- The field history of a case has a tests category: tests of the area, the areas above and inside it and the whole farm, with numbers out of range first, for people with `lab_tests.view`.

## Plant health (Phase 3)

- Knowledge base: `symptoms`, `health_conditions` (diseases, pests, deficiencies, disorders, weeds) with weighted symptoms (`health_condition_symptoms`, weight 1–5), crops (`health_condition_crops`, none = any crop) and `treatments` → `treatment_lines` (active ingredient, dose range per litre / plant / hectare, method, repeats, interval, usual PHI). Global rows are curated in the admin panel; organizations add their own or customise a global one (a copy with its own symptoms, crops and treatments), like the crop catalogue. Other records store root ids.
- `HealthKnowledgeSeeder` adds a starter set (36 conditions, 56 symptoms) for the launch crops, all marked "needs expert review". Doses are only given for well-established generic products; the label always wins.
- Symptom checker (`KnowledgeBase::check`, org panel page): scores each condition by the harmonic mean of weighted recall and precision, and lists telltale symptoms still to check. For owners, managers, doctors and engineers (`symptom_checker.use`); `knowledge_base.manage` lets the same roles add and customise entries.
- Pesticides in stock carry registration number, formulation, WHO toxicity class, PHI (days) and REI (hours).
- Cases (`health_cases`, numbered per organization): anyone with `health_cases.report` (everyone but viewers) reports a problem from the web app on the phone, for chosen plants (map selection, plant card) or a whole field or block, with symptoms, photos, severity and an urgent flag. Doctors, engineers and managers of the farm are notified; workers see only their own reports. The case page, in the panels and in the web app, shows the field history by category (`FieldHistory`: fertilizer and irrigation with the plans in effect, treatments, tasks, growth stages, stems for crops that grow in mats, harvests, notes); in the web app only for people who see every case. Case reporting is in every package.
- The doctor works in the doctor panel (`/doctor/{organization}`, with an organization switcher; managers use the same pages in the org panel under Health cases): examinations (`health_case_examinations`, with symptoms and photos), diagnoses (`diagnoses`, provisional until confirmed or ruled out; the checker's suggestions come first) and lab samples (`lab_samples`, result text and file). Examining and diagnosing need `health_cases.manage` and the **Agricultural Doctor** add-on (`modules.agri_doctor`) on the farm; managers assign a doctor, set the priority and close or reopen cases. The demo seed adds `doctor@example.test` and subscribes the demo farm to the add-on.
- Prescriptions (`prescriptions` → `prescription_lines`): written by a doctor (`prescriptions.sign` + the add-on) on the case's Prescriptions tab, from stock products or practices, optionally filled from the knowledge base (a product in stock with the same active ingredient is picked). Signing records the doctor's name and time and is final; "New version" makes a draft copy that replaces it when signed (open applications of the old version are cancelled). PDF in Arabic or English (`mpdf`).
- Signing creates one treatment task per application (`prescription_applications`) and one follow-up task for the doctor, due 7 days (configurable) after the last application. A treatment task is finished by recording the application on its page in the web app: quantities used come out of the chosen warehouse (`prescription_application_items` → stock movements). Case plants are marked under treatment; they go back to healthy when the case closes, which also cancels open applications.
- Safety intervals (`spray_restrictions`): each recorded application (and each fertilizer application whose product has a PHI or REI) restricts its plants, area or farm. Harvests inside a running pre-harvest interval are refused; the owner (`harvests.override_phi`) can go ahead with a reason saved on the harvest. Running re-entry intervals show as "No entry until…" on the plant card, the map's plant panel and tasks in that area.
- Doctor panel: the doctor's work list (new cases, own active cases, follow-ups due this week, late treatments) and the case, prescription and knowledge base pages. Any user with the doctor role on a farm that has the add-on can open it; the org panel links to it from the user menu.
- Engineer panel (`/engineer/{organization}`, with an organization switcher): for users with the engineer role on a farm that has the Agricultural Engineer add-on (`modules.agri_engineer`); the org panel links to it from the user menu. The home page lists tasks overdue or due in 7 days, fertilization plans to approve and new health cases; the menu has tasks, fertilization and irrigation plans, crop calendars, stock, equipment, health cases (to follow, not to handle), symptom checker, disease library and health reports. The pages are the org panel's own with the same permissions, limited to the add-on farms (`PanelFarms`) and what the whole organization shares.
- Members (org panel → Members): the owner adds people by email (a temporary password is shown for new accounts), picks their role and the farms they work on (owners and managers see every farm), and can set an end date. A consultant doctor is a member of type consultant with the doctor role, limited to the chosen farms, with an optional end date.
- Health reports (org and doctor panels, `reports.view`): cases reported, still open, plants affected and average days to close; counts by severity, status and disease; safety-interval compliance (harvest blocks and no-entry areas now, treatments recorded late, harvests the owner allowed inside a pre-harvest interval with the reason). Pick one farm to follow how diseases spread week by week: the base package follows 2 at a time (`analytics.disease_spread.max_diseases`), Advanced Analytics any number.
- Map health layer ("Plant health" button on the farm map): plants and areas with a case are coloured by severity, the rest grey; filter by disease, optionally include cases closed in the last 90 days, and open a case from the list. Workers who only report see their own cases.

## Analytics (Phase 7)

- Pages at `/farms/{farm}/analytics/{tab}`, for people with `reports.view`; `AnalyticsAccess` decides which tabs a person sees (each also needs the module's own view permission, costs need `costs.view`) and which ones the farm's plan includes. The page's numbers, PDF and Excel come from the same service.
- `SeasonFacts` is what every analysis reads: one `SeasonFact` per season, area and crop, worked out from the farm's records when asked and kept for the request. Add a new figure there, not in a page. Call `flush()` after changing records in the same request (tests do).
- Records for a larger place are divided between its areas by size, or by trees when a size is missing. Harvests of trees count for the area the trees stand in.
- Costs: `FarmCosts` adds up `farm_costs` (typed in by hand in the organization panel) and what stock, treatment and maintenance records already hold. Don't let people type in anything that is already counted there.
- `FertilizerEffect` compares areas within the same season. `Stats` has the t-test, confidence interval and correlation; a link needs at least five pairs before it is shown.
- `SoilAnalysis` puts soil and leaf results next to the yield. `SeasonFacts` picks the sample for each harvest (`SeasonFact::$tests`, by `soil.ph`): the newest in the year before the last harvest, of the area, of the places inside it, or of the closest one around it. Numbers from different lab methods are never mixed. Areas sharing a sample count once, and because many numbers are looked at, a link must be stronger before the page calls it clear (Bonferroni).
- Never state a cause: the texts say what was compared and whether the difference may be chance.
- Saved reports store the figures' names, not the numbers. `analytics:send-reports` runs daily at 06:00 and emails those due, with only the figures each person may see.
- `/dashboard` starts with figures for owners and farm managers (`Services/Dashboard/FarmDashboard`), for one organization's farms together or one of them. `BLOCKS` lists what each block needs: a permission, and for an add-on's block its feature. A block counts only the farms that have both and names them when some are left out. Season figures come from `SeasonFacts`, so they match the farm's analytics pages. The figures are a deferred prop, so the tasks don't wait for them.
- The admin panel's dashboard shows the platform's own figures (`Billing/Services/PlatformAnalytics`): money by the day the customer paid, farm states by the same rules as `FarmBillingStatus`, packages and add-ons of paid farms only (a trial has every add-on), and organizations nobody of the customer's own used in 30 days. Farms' harvests, costs and profit never appear there.
- To see the pages with data: `php artisan db:seed --class=DemoAnalyticsSeeder` (local only) adds two farms with five seasons to the demo organization. In that data the compound fertilizer raises the yield and the potash does nothing, which the fertilizer page should find.
