# OpenEMR Clinical Assistant

A SMART on FHIR app for clinicians using OpenEMR: what changed since the last visit, and what still
needs attention. It is read-only, uses no AI, and talks to OpenEMR only through the FHIR API.

**In development, not ready for clinical use.** See the
[project epic](https://github.com/sjpadgett/oe-smart-clinical-assistant/issues/1) for what it is
and where it's going, and [docs/SPEC.md](docs/SPEC.md) for the version 1 specification.

## What works now

- Launch from a patient's chart, or standalone with OpenEMR's patient picker
- Locked to one patient per launch. Every record is checked against that patient
- The **Briefing** tab: what changed since the last encounter, or in a period you choose. **Items to review**
  lists flagged labs, referrals open too long (30 days unless you change `referral_days`), overdue tasks and
  records that didn't load. Each item names its rule and links to its record
- The **Timeline** tab: encounters, reports, prescriptions, problems, referrals and questionnaires in one list,
  newest first, with a filter by type. Records without a full date are listed apart
- The **Results** tab: labs and vital signs by test and unit, with charts, the change since the last
  value, and a link to each source record. It shows two years until you press **Load all dates**
- The **Data** tab: which kinds of records loaded, and which failed, were incomplete or weren't allowed

### Known issue

- **Closing OpenEMR's dialog with the X doesn't clear the patient in Firefox.** The page sends its close
  request, but `close.php` answers 401, probably because Firefox leaves the session cookie out once the
  frame is gone. The data then stays until the sign-in ends. Use the app's **Close** button first.

## Try it

You need PHP 8.1+ with curl, a web server with HTTPS, and OpenEMR 8.6.0 or later with the FHIR API on.
There is nothing to build and no database.

1. Copy `config.sample.php` to `config.php` and set `app_url` to the public address of `public/`.
   Serve only `public/`.
2. Register with your OpenEMR. `--iss` is OpenEMR's address, not the app's:
   ```
   php bin/register.php --iss=https://ehr.example.org/apis/default/fhir
   ```
3. In OpenEMR, open **Admin > System > API Clients** and enable **OpenEMR Clinical Assistant**.
4. Open a patient. In the **SMART Enabled Apps** card, press **Launch**. The [usage guide](docs/USAGE.md) explains
   each tab.

Before anyone else uses it, follow the [install guide](docs/INSTALL.md): session files, permissions and
large charts need settings of their own.

## Where patient data goes

- Loaded records and the access token are kept in the server's PHP session files. They never go into
  a database, and the token never reaches the browser.
- The app deletes them when you press **Close**, when you close OpenEMR's dialog (see the known issue), or at
  the next request after the sign-in ends (about an hour). In a browser tab of its own, use **Close**: closing
  the tab doesn't delete them. If the browser never comes back, PHP's own session cleanup deletes the file.
- Set `session.save_path` to a folder that only the web server can read, and make sure PHP's session
  cleanup runs.
- `var/access.log` records who loaded which kinds of records and whether it worked. It holds no
  names, clinical values or tokens.

## Tests

```
php tests/unit.php
php tests/e2e.php
php tests/large.php
```

The end-to-end test runs the app over HTTP against a mock server that fails in the ways the
specification covers: refused, broken and incomplete results, and other patients' records. The last one times a very large chart.

## License

GNU General Public License v3. See [LICENSE](LICENSE).
