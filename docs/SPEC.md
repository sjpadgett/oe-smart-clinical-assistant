# OpenEMR SMART Clinical Assistant: v1 spec

**Status:** approved 2026-12-26. Step 1 built and launched from a real chart. Step 2 built, not yet checked with real labs.
**Repository:** `sjpadgett/oe-smart-clinical-assistant` (standalone, GPL-3.0)

## 1. Goal

A clinician opens the app from a patient's chart and sees, on one page, what changed since the last
visit and what still needs attention. Every statement links to the record it came from.

v1 is read-only, uses fixed rules, and has no AI.

**v1 succeeds if** a clinician can prepare for a follow-up visit from the app without opening the
chart's separate lab, medication, referral and encounter screens, except to check a source.

## 2. Scope

| In v1 | Not in v1 |
|---|---|
| Launch from the chart, plus standalone launch with OpenEMR's patient picker | Following patient changes in OpenEMR (FHIRcast) |
| Briefing for a chosen period | AI summaries, "ask the chart", note drafting |
| Items to review | Drug interaction or duplicate-therapy checks |
| Timeline | Writing anything to the chart |
| Lab and vitals trends | Patient-facing use |
| Link from each item to its source data | Documents, immunizations, procedures, care plans, goals |

## 3. Screens

One page with a fixed header and four tabs.

**Header:** name, date of birth, age, sex, MRN, time the data was loaded, **Refresh**, and
"Locked to this patient. To change patients, launch again from the chart." Always shown, even when
OpenEMR says it is already showing a patient banner, because the app may be on a second monitor.

### 3.1 Briefing (default tab)
Period: **since last encounter** (default), 30 days, 90 days, 1 year, custom.

- Last encounter: date, type, reason
- Items to review (section 4)
- Active problems, with those recorded in the period marked **new**
- Active medications, with those in the period marked **new**, **stopped** or **modified**
- Allergies
- Lab results in the period, flagged results first
- Latest vitals with the previous value
- Open referrals and tasks
- Questionnaires completed in the period

"Last encounter" is the most recent one before the encounter passed at launch. If none was passed, it
is the most recent one before today. The header of the section states the date used. With no earlier
encounter, or when encounters didn't fully load, the tab shows 90 days and says why.

- Encounter diagnoses aren't listed as problems. They are counted, and listed in the Timeline.
- Undated flagged labs and undated open referrals can't be judged by R1 to R3, so they are counted under
  the items instead.
- With no allergy recorded, the tab says that OpenEMR doesn't send whether "no known allergies" was confirmed.

### 3.2 Timeline
Encounters, lab reports, prescriptions, problems, referrals and questionnaires, newest first, with a
filter by type. Undated records are listed separately, not hidden. Each date says what it is: a
prescription's is when it was added, a problem's when it was recorded, a report's when it was reported.

### 3.3 Results
Labs grouped by LOINC code and unit, with a table and line chart. Vitals the same way.

- Values are compared only when the code **and** unit match. v1 does no unit conversion.
- Results without a LOINC code are listed but not trended.
- Text results are listed, not charted.
- The lab's own flag is shown as sent. The app never works out "abnormal" from a range.
- Change is shown as a number and direction, never as "better" or "worse".
- Results entered in error or cancelled are listed, struck through, but not compared or charted.
- Numbers sent without a unit are listed but not compared.
- The tab shows two years. **Load all dates** searches again with no date limit, which also finds
  records that have no date.

### 3.4 Data
What was requested, what loaded, what failed and what wasn't authorized, by record type.

## 4. Review rules

Each item shows the rule that raised it, the source record and its date. Rules only report recorded
facts; none recommends treatment.

| ID | Level | Raised when |
|---|---|---|
| R1 | High | A lab result in the period is flagged `HH` or `LL` |
| R2 | Medium | A lab result in the period is flagged `H`, `L` or `A` |
| R3 | Medium | A referral is still `active` more than 30 days after its date (days configurable) |
| R4 | Medium | An open task is past its due date |
| R5 | Info | A record type failed to load or wasn't authorized |

R3 wording: "No reply or completion is recorded in OpenEMR." It must not say the visit didn't happen.
Results corrected or marked entered-in-error follow their latest status and raise nothing when void.

## 5. Safety requirements

1. **Never show a gap as a negative.** "None recorded" appears only after a successful, complete
   load. Otherwise the section says "Could not load" or "Not authorized". A search limited by date
   says "None dated since…" and warns that undated records are not included.
2. **One patient per launch.** The patient comes only from the token response. Every returned record
   is checked against that patient, and a mismatch is discarded and reported.
3. **Partial data is labelled** wherever it is used, including in the review list.
4. **No interpretation.** Values, flags and statuses are shown as recorded.
5. Every page says "Check the source record before acting."

## 6. OpenEMR interface

### Launch and scopes
SMART EHR launch: authorization code, PKCE S256, confidential client. Read-only scopes:

```
openid fhirUser launch
user/Patient.rs user/Encounter.rs user/Condition.rs user/Observation.rs
user/MedicationRequest.rs user/AllergyIntolerance.rs user/DiagnosticReport.rs
user/ServiceRequest.rs user/Task.rs user/QuestionnaireResponse.rs
```

Standalone launch replaces `launch` with `launch/patient`.

- `user/` scopes let the token read any patient the clinician can. OpenEMR's scopes therefore don't
  enforce the patient lock: **the app must** (safety requirement 2).
- OpenEMR also applies the clinician's own permissions, so sections can differ by user. Encounters
  need a different permission (`encounters / auth_a`) from most clinical data (`patients / med`).
- Access tokens last one hour. v1 doesn't request a refresh token; when the token expires, the app
  hides the patient's data and asks for a new launch.

### Data requests

| Resource | Request | Notes |
|---|---|---|
| Patient | read by id | |
| Encounter | `patient`, `date` | |
| Condition | `patient` | Active and new are worked out in the app |
| Observation, labs | `patient`, `category=laboratory`, `date` | `date` searches the lab **report** date |
| Observation, vitals | `patient`, `category=vital-signs`, `date` | |
| MedicationRequest | `patient` | Current state only; earlier doses aren't available |
| AllergyIntolerance | `patient` | |
| DiagnosticReport | `patient`, `date` | Lab reports for the timeline |
| ServiceRequest | `patient`, referral category | Has working paging |
| Task | `patient` | Has working paging |
| QuestionnaireResponse | `patient` | |

- Most of these ignore `_count` and return everything that matches. Trends default to two years,
  using `date`; older results load on request.
- **Undated records:** OpenEMR leaves records with no date out of a search by `date`. Lab results and
  reports can have no report date, so they can be missed. The app says so. **Load all dates** includes them.
- `/metadata` decides which sections are offered, and the granted scopes decide which are requested.
- Results are kept in the server session, which means patient data in session files on disk. They are
  deleted on **Close**, when OpenEMR's dialog closes, and when the token expires. The install guide
  requires a private session folder. **Refresh** reloads them.
- **Large charts:** each chart is kept compressed, and only the one being viewed is unpacked. As plain arrays,
  a chart of 10,000 records was too big to save under PHP's default 128 MB, and PHP dropped it without an
  error, so every page loaded it again. The app raises a lower limit to 512 MB.
- **Closing the dialog:** OpenEMR opens the app in a dialog, one at a time, and removes its frame on
  close. The page then submits its own Close form. This is best effort: if the browser doesn't send
  it, or the dialog closes before the page has loaded, the data goes when the token expires.
  Reloading only the frame also closes the patient. **Open issue:** in Firefox 162 the live close request
  got a 401 (2026-12-26), probably sent without the session cookie, so the X doesn't clear the patient there.

### Known OpenEMR limits
- **Reference ranges:** only ranges like `4.0-5.6` reach FHIR. `>60`, `<5.7` and `0-5` are lost
  (`FhirObservationLaboratoryService.php:265`). Until fixed in core, the app shows "Range not
  supplied by the API", not "no range".
- **Encounter status:** every encounter is sent as `finished`, so the app does not show encounter status.
- **Medication changes:** "modified" means the record changed, and may not mean a dose change. The
  app says "record modified". When there is no modified date OpenEMR sends the time of the request, so a
  date within a minute of loading is ignored.
- **Medication end dates:** OpenEMR sends `completed` for an active medication with any end date, even a
  future one, and doesn't send the date. The app lists these apart, as "may still be in use".
- **Allergy names:** an allergy without a code has its name only in the narrative, so the app reads it there.
- **Dates across a clock change:** OpenEMR writes a stored time with today's UTC offset, not the one in force
  on that date (`UtilsService::getLocalDateAsUTC`). The app puts the stored clock time back, which needs
  `timezone` in `config.php` to be OpenEMR's zone.
- **Reports:** a lab report is sent only when its order has `laboratory_test` in `procedure_order_title`, as the
  order form saves it. Imported or scripted orders may not, so their results load without a report.
- **Allergy dates:** OpenEMR sends none, so allergies are never marked new.

## 7. Design

Start from `oe-smart-questionnaire`: copy its launch, session, HTTP, FHIR read, registration and
security-header code, and drop its write and patient sign-in paths. Keep its approach: plain PHP, no
runtime Composer dependencies, no database, token never sent to the browser, strict CSP.

New parts:

| Part | Job |
|---|---|
| `ChartLoader` | Loads each resource and records loaded / failed / not authorized |
| `PatientGuard` | Rejects records that aren't for the launch patient |
| `Briefing`, `Timeline`, `Trends` | Build each tab from loaded data; no HTTP calls |
| `ReviewRules` | One small class per rule |

Charts are small SVG line charts drawn on the server, so no chart library or script is needed. Copy the shared SMART code for v1; extract a common package only
if a third app needs it. FHIRcast needs no work now beyond keeping launch context in one class.

**Logging:** time, user, launch id, resource types and outcome. No names, clinical values, tokens or
query strings.

## 8. Decision support registration

R1 to R4 may count as evidence-based decision support under ONC (b)(11). OpenEMR lets a client register
as `evidence` or `predictive` and shows clinicians its source attributes. **Proposed:** register v1 as
`evidence` and fill in the attributes. Any later AI version would need its own review, probably
as `predictive`. This is an engineering reading, not a compliance opinion.

## 9. Acceptance

1. Launching from two charts in two windows never mixes patients.
2. A mock server returning another patient's record: the record is discarded and reported.
3. Each resource failing or being refused shows the right message, never "None recorded".
4. Each rule has tests for raised, not raised, and missing data.
5. Different units, missing LOINC, text values and missing dates behave as in section 3.
6. An expired token hides patient data.
7. Works on XAMPP `openemr-dev` with a sparse chart and a large one. Target: briefing shown within
   5 seconds on the large chart, to be adjusted once measured.
8. The network log shows only GET requests to FHIR.

## 10. Build order

1. **Launch and header:** working launch, patient lock, Data tab
2. **Results:** labs and vitals trends
3. **Briefing and review rules**
4. **Timeline**
5. **Hardening:** large chart, permissions, install guide

**Live check, 2026-12-26, `openemr-dev`, one test patient launched from the chart:** all ten searches
were accepted, in about one second.

| Result | Records |
|---|---|
| Returned records, all confirmed as the patient's | Encounters, conditions, vitals, medications, tasks, questionnaire responses |
| Returned none, so not yet proven with real data | Labs, allergies, diagnostic reports, referrals |

The second group needs a patient who has those records. Labs must be checked before step 2 is finished.

**Second live check, 2026-12-26, all tabs:** launched twice from the chart in Firefox. All ten searches
succeeded, every tab, Timeline filter and source link opened, there were no PHP errors, and the app's
**Close** button worked. The user compared the pages and found them right. Whether this patient has labs,
allergies, reports or referrals wasn't confirmed, so the second group above still stands.

**Third live check, 2026-12-26, three made-up patients with test records:** four launches in Firefox, all ten
searches succeeded each time, no PHP errors, and **Close** worked. The user found the pages right. Labs,
allergies, reports and referrals are now proven with records entered straight into the database, not yet with
ones entered in OpenEMR's screens. **Load all dates** wasn't used, so older and undated labs were checked
only outside the browser.

**Hardening, 2026-12-26:** a made-up chart of about 10,000 records opens in about 2 seconds under a starting limit of
128 MB, not counting the server's own time. OpenEMR's FHIR code took about 1 second for the fullest patient on
`openemr-dev` (about 600 records, all dates). A chart that large hasn't been opened live. Limited roles were checked
with the mock server and by reading OpenEMR's role setup, not by signing in as one.

**Fourth live check, 2026-12-26, the hardened version:** the fullest patient on `openemr-dev`, in Firefox. **Load all
dates** brought in the older labs and vital signs (about 550 in all) in about a second, the next eight pages didn't load the
chart again, there were no PHP errors, and **Close** worked. The user found the pages right. An undated lab hasn't
been viewed live.

## 11. Decisions

| # | Question | Decision |
|---|---|---|
| 1 | Minimum OpenEMR version? | 8.6.0 |
| 2 | Days before an open referral is raised? | 30, configurable |
| 3 | Register as evidence-based decision support? | Yes |
| 4 | Fix reference ranges in core before release? | Yes, as a separate PR |
| 5 | Repository under `sjpadgett` or `openemr`? | `sjpadgett` until v1 works |
