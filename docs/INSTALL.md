# Install guide

For the administrator who sets the app up beside OpenEMR. The app is **in development and not ready for
clinical use**; install it on a test system.

## 1. What you need

| | |
|---|---|
| OpenEMR | 8.6.0 or later, over HTTPS, with the FHIR API on |
| PHP | 8.1 or later with `curl`, `session` and `zlib` |
| Web server | Any that runs PHP, over HTTPS |
| Database, build step | None |

In OpenEMR, open **Admin > Config > Connectors** and check:

- **Site Address Override** is OpenEMR's public address, such as `https://ehr.example.org`
- **Enable OpenEMR Standard FHIR REST API** is on

**HTTPS is required.** OpenEMR shows the app in a frame. When the app is on another site, browsers keep its
cookie only over HTTPS, and without the cookie every sign-in fails.

**Put the app on OpenEMR's own address if you can**, such as `https://ehr.example.org/clinical-assistant`. On
another site its cookie is a third-party one, and a browser set to block those stops every sign-in, even over HTTPS.

## 2. Copy the files

Put the project somewhere the web server can read, and serve **only `public/`**. The `.htaccess` files refuse
the rest on Apache if the whole folder is exposed by mistake. Other web servers ignore those files.

Apache, for an app at `https://ehr.example.org/clinical-assistant`:

```apache
Alias /clinical-assistant /srv/oe-smart-clinical-assistant/public
<Directory /srv/oe-smart-clinical-assistant/public>
    Require all granted
    AllowOverride None
</Directory>
```

Then copy `config.sample.php` to `config.php` and set:

| Setting | Value |
|---|---|
| `app_url` | The public address of `public/`, exactly as browsers use it |
| `contact` | An address OpenEMR's administrators can write to |
| `timezone` | **The same zone as OpenEMR.** Otherwise times can be an hour out across a clock change |
| `referral_days` | Days a referral may stay open before the Briefing raises it |
| `data_dir` | Where the credentials and access log go. The default is `var/`. Never under `public/` |
| `verify_tls` | Leave it `true`. `false` lets anyone on the network pose as OpenEMR |

The web server needs to write to `data_dir`, and to nothing else in the project.

## 3. Keep patient data private

While a patient is open, their records and the access token are in PHP's session files. Give the app a session
folder of its own that only the web server's user can read.

Linux, in the PHP-FPM pool or virtual host that serves the app:

```ini
php_admin_value[session.save_path] = /var/lib/clinical-assistant/sessions
```

```
sudo install -d -o www-data -g www-data -m 700 /var/lib/clinical-assistant/sessions
```

Windows and XAMPP: the default `C:\xampp\tmp` can usually be read by every user of the computer. Make a new
folder, remove inherited permissions, give only the web server's account access, and set it with
`php_admin_value session.save_path` in the app's virtual host.

**Make sure expired files are deleted.** The app removes a patient on **Close**, or at the browser's next
request after the sign-in ends. If the browser never comes back, only PHP's cleanup deletes the file. Some Linux
packages turn that cleanup off (`session.gc_probability = 0`) and use a scheduled job that covers only the default
folder. In that case add one for this folder:

```
*/15 * * * * www-data find /var/lib/clinical-assistant/sessions -type f -mmin +60 -delete
```

## 4. Register with OpenEMR

Run this as the web server's user. The credentials file can be read only by the user who made it.

```
sudo -u www-data php bin/register.php --iss=https://ehr.example.org/apis/default/fhir
```

`--iss` is **OpenEMR's** address, not the app's; the app's own address is `app_url` in `config.php`. `default` is
the OpenEMR site's name. On Windows, run `php bin\register.php --iss=...` in the project folder.

The app keeps the credentials in `var/clients.json`, one entry for each OpenEMR it is registered with.

Then in OpenEMR open **Admin > System > API Clients**, check that the redirect address is yours, and enable
**OpenEMR Clinical Assistant**.

If `app_url` changes, or the client is deleted in OpenEMR, register again with `--force`. That makes a new client
and replaces the saved credentials, so the app stops working until you enable the new client. Disable the old one.

**Trying it on one computer:** `app_url` can be a `https://localhost/...` address even when OpenEMR is elsewhere.
OpenEMR never connects to the app; your browser does, and the app calls OpenEMR. It works only from a browser on that
computer.

## 5. Who can see what

The app asks for read-only access and shows only what OpenEMR's FHIR API allows the signed-in user. In OpenEMR's standard
roles:

| Role | What the app shows |
|---|---|
| Administrators, Physicians, Emergency Login | Everything |
| Clinicians | Everything except encounters. The Briefing can't tell the last encounter, so it shows 90 days and says why |
| Front Office, Accounting | Not useful: no clinical records |

- Encounters need **Authorize - any encounters**; the other clinical records need **Medical/History**; and nothing
  opens without **Demographics**. Change roles in **Admin > ACL**.
- What a user may not see is labelled **Not authorized**. It is never shown as "none recorded".
- **Sensitive encounters are not hidden.** OpenEMR's FHIR API doesn't check an encounter's sensitivity. Users who
  can't open an encounter marked **high** in OpenEMR can still see data from it here:
  - Clinicians: its lab results, vital signs and lab reports
  - Accounting: the encounter itself, with the reason for the visit

  FHIR doesn't say which encounters are sensitive, so the app can't hide or label them. Any other app that signs in as
  these users gets the same data. OpenEMR offers an enabled app to every user, not to chosen roles, so **if your clinic
  relies on sensitivity, don't enable the app** until OpenEMR is fixed. The work is discussed in [openemr/openemr#15982](https://github.com/openemr/openemr/issues/15982).

## 6. Check it

1. Open a test patient and press **Launch** in the **SMART Enabled Apps** card. If the card is folded, click its title.
2. The app opens on **Briefing**, with that patient's name at the top.
3. **Data** shows **Loaded** for each kind of record the user may see.
4. Compare a few values and dates with the chart.
5. Press **Close**, then the browser's reload: the patient must not come back.
6. From another computer, `/var/clients.json` and `/config.php` must not be served from any address.

## 7. Large charts

The app raises PHP's memory limit to 512 MB when it is lower. If your server fixes the limit
(`php_admin_value`), allow at least 256 MB. With too little, the app shows an error page, not a partial chart.

Measured with a made-up chart of about 10,000 records on a development computer: 2 seconds or less for each page, not
counting OpenEMR's own time. Run it on your server with `php tests/large.php`.

Give PHP and any proxy at least 180 seconds for a request. The app waits up to 45 seconds for an answer, and stops asking
for further pages after a minute. It labels what is missing.

## 8. Looking after it

- `access.log` in `data_dir` records who opened the app, when, and what loaded. It holds no names, clinical
  values or tokens. Rotate and keep it under your own audit policy.
- **To update:** replace the files, but keep `config.php` and `data_dir`.
- **To remove:** disable the client in OpenEMR, then delete the project, `data_dir` and the session folder.

## 9. When something is wrong

| You see | Likely cause |
|---|---|
| The app isn't in the patient's chart | The client isn't enabled in **API Clients** |
| "Session ended" straight after sign-in | The cookie was dropped: no HTTPS, or `app_url` differs from the address in use |
| An error about `clients.json` | Registered as another user. See step 4 |
| Every kind of record is **Not authorized** | The user's role. See step 5 |
| Times are an hour or more out | `timezone` isn't OpenEMR's zone |
| "The page could not be shown" | PHP's memory or time limit. See step 7 |
| Lab results without a report in the Timeline | The order wasn't saved as a laboratory test. OpenEMR then sends no report |
| In Firefox, the patient is still stored after closing with the X | A known issue. Use **Close** |

## 8. If it doesn't open

| You see | Cause and fix |
|---|---|
| **No SMART configuration at ...** when registering | `--iss` isn't OpenEMR's FHIR address, or this computer can't reach it. Open the address with `/.well-known/smart-configuration` added |
| **Already registered** | Nothing to do, unless you want a new client: then add `--force` |
| The app isn't in the card | The client isn't enabled in **Admin > System > API Clients** |
| **This app can't open here** | `var/clients.json` has no entry for this OpenEMR, or was deleted. Register again |
| **Sign-in not recognized**, every time | The browser didn't return the app's cookie. Use HTTPS, put the app on OpenEMR's own address, or allow third-party cookies for the app |
| A blank frame | The browser doesn't trust the app's certificate. Open the app's address in a tab of its own to see the warning |

To use the app, see the [usage guide](USAGE.md).
