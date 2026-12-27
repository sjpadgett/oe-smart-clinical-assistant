# Using the Clinical Assistant

For clinicians. The app shows what changed in a patient's chart since the last visit and what may still need
attention. It is **in development and not ready for clinical use**.

It only reads. It can't change the chart, it uses no AI, and it doesn't recommend treatment. **Check the source
record before acting.**

To set it up, see the [install guide](INSTALL.md).

## Open it

1. Open the patient in OpenEMR.
2. On the **Dashboard**, find the **SMART Enabled Apps** card. If it is folded, click its title.
3. Press **Launch** beside **OpenEMR Clinical Assistant**.

The app opens over the chart, already set to that patient. OpenEMR may ask you to approve what it can read.

The bar at the top names the patient on every page, with date of birth, age, sex and record number. Below it is
the time the data was loaded. The app stays **locked to this patient**: to see another, close it, open the other
chart and launch again.

| Button | What it does |
|---|---|
| **Refresh** | Loads the records again. The app doesn't update by itself |
| **Close** | Deletes this patient's data from the app |

Press the app's **Close** before OpenEMR's X. In Firefox, the X alone doesn't delete the data; it stays until the
sign-in ends, about an hour.

## Briefing

Opens first. It shows changes from a start date to now: since the **last encounter**, the last **30 days**,
**90 days** or **1 year**, or from a date you pick. The last encounter is the one before today, or before the
encounter you had open when you launched. If there is none, the app shows 90 days and says so.

**Items to review** come from five fixed rules. Each item names its rule and links to its record.

| Rule | Level | Raised when |
|---|---|---|
| R1 | High | A lab result in the period is flagged HH or LL |
| R2 | Medium | A lab result in the period has any other abnormal flag |
| R3 | Medium | A referral has been open more than 30 days. Your administrator can change the number |
| R4 | Medium | An open task is past its due date |
| R5 | Info | Some records didn't load, or you aren't allowed to see them |

The rules use the flag the laboratory sent. The app doesn't judge a value itself, so **an unflagged result is not
raised, however unusual it is**. "The rules raised nothing" doesn't mean the chart is clear.

Below that are active problems, medications, allergies, labs in the period, latest vital signs, open referrals and
tasks, and questionnaires completed in the period. Entries dated in the period are marked **new**.

- **Has an end date, may still be in use:** OpenEMR calls a medication completed when it has any end date, even a
  future one. Check the chart.
- **No allergies listed** doesn't mean "no known allergies". OpenEMR doesn't send whether that was confirmed.

## Timeline

Encounters, reports, medications, problems, referrals and questionnaires in one list, newest first. Use the buttons
at the top to show one kind. The word under each date says what it means: a medication's date is when it was
**added**, not when the patient started it. Records without a full date are listed at the end.

## Results

Each lab test and vital sign has its latest value, the change since the one before, a chart and a table. Values
are compared only when the test and unit are the same.

It shows **two years** at first. Press **Load all dates** for older results and those without a date.

**Range: Not supplied by the API** means OpenEMR didn't send the laboratory's range. Look for it in the chart.

## Data

Which kinds of records loaded, how many, and from what period. Look here when something seems to be missing.

| Status | Meaning |
|---|---|
| **Loaded** | All of it loaded for the period shown |
| **Not authorized** | Your OpenEMR role can't see these records. It doesn't mean there are none |
| **Incomplete** or **Could not load** | Some or all of it is missing. The details say why. Try **Refresh**, then check the chart |
| **Not offered by this server** | This OpenEMR doesn't send these records to apps. Check the chart |

## Source

Every item has a **Source** link. It shows the record exactly as OpenEMR sent it, for checking where a value came
from. It is technical; for clinical detail, open the chart.

## If something goes wrong

| You see | What to do |
|---|---|
| The app isn't in the card | Reload the chart. If it is still missing, ask your administrator to enable it |
| **This app can't open here** | The app isn't registered with this OpenEMR. Ask your administrator |
| **Sign-in not recognized** | Launch again from the chart. If it happens every time, your browser is probably blocking the app's cookie: see the [install guide](INSTALL.md#8-if-it-doesnt-open) |
| **Session ended** | Sign-ins last about an hour. Launch again from the chart |
