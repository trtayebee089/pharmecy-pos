# Deploy Pharnix to the shared hosting (hivelabsbd.com)

This is a temporary home until the VPS:
- the POS is at `https://pharnix.hivelabsbd.com`
- the API is at `https://pharnix-api.hivelabsbd.com`

Pharmacy databases are MySQL databases you make in the hosting panel (`TENANCY_DATABASES=panel`).

## Once, in the hosting panel

1. **SSH access.** Turn on SSH and add this computer's public key. Note the host, port and username, and add them to `~/.ssh/config` as an alias (for example `hive-hosting`).
2. **PHP.** The libraries need PHP 8.4.1+. The command line `php` on this hosting is 8.3, so deploy with `PHP_BIN=/opt/alt/php84/usr/bin/php` and use that binary in the cron lines. The deploy then gives the API folder PHP 8.4 through its own `.htaccess` (`AddHandler application/x-httpd-alt-php84___lsphp .php`), so the website's PHP setting in hPanel, shared with the other apps on hivelabsbd.com, stays as it is. The POS is static files and needs no PHP.
3. **Subdomains.** Create `pharnix` and `pharnix-api` on `hivelabsbd.com`. If the domain's DNS is at this hosting, the records are created with them.
   - Turn on SSL for both.
   - Note each subdomain's folder, for example `~/domains/hivelabsbd.com/public_html/pharnix`. These are `POS_DOCROOT` and `API_DOCROOT`.
4. **Databases.**
   - Create the MySQL database `<account>_pharnix` and the user `<account>_pharnix`, and give that user ALL PRIVILEGES on it.
   - `<account>` is the panel's prefix, like `u123456789`.
5. **Cron jobs** (every minute, with the same PHP binary):
   ```
   cd ~/pharnix/current/api && /opt/alt/php84/usr/bin/php artisan schedule:run >/dev/null 2>&1
   cd ~/pharnix/current/api && /opt/alt/php84/usr/bin/php artisan queue:work --stop-when-empty --max-time=50 >/dev/null 2>&1
   ```

## Deploy (from the repository root, on a committed HEAD)

```bash
DEPLOY_HOST=pharma-hostinger PHP_BIN=/opt/alt/php84/usr/bin/php \
API_DOCROOT='~/domains/hivelabsbd.com/public_html/pharnix-api' \
POS_DOCROOT='~/domains/hivelabsbd.com/public_html/pharnix' \
bash deploy/shared-hosting/deploy.sh
```

- **First run.** It uploads the release, creates `~/pharnix/shared/.env` with a new app key, and stops.
  - On the server, replace every `<account>` and `CHANGE_ME` in that file: the database names, the user and the password.
  - Then run the same command again.
  - Until then, every deploy refuses to go live.
- **Later runs.**
  - It runs the platform migrations, then every pharmacy's migrations, and switches `~/pharnix/current` to the new release.
  - The two subdomain folders become links into the new release. Whatever the panel put there is moved aside to `<folder>.before-pharnix-<time>`, never deleted.
  - The newest 3 releases are kept.
- **Dry run.** `DRY_RUN=/tmp/release.tgz` builds the release without uploading it.

## A new pharmacy

```bash
ssh -t pharma-hostinger
cd ~/pharnix/current/api
/opt/alt/php84/usr/bin/php artisan tenants:create acme "Acme Pharmacy" --owner-name="Owner" --owner-email=owner@acme.test
```

1. The first run stops and names the database to make, for example `u123456789_ph_4`.
2. In the panel (Databases → Add database → Hostinger MySQL), create that database with its own user. Hostinger gives every database its own user, so name it after the database (`ph_4` → `u123456789_ph_4`).
3. Run the same command again with `--db-user=u123456789_ph_4`. It asks for that user's password at a hidden prompt and stores it encrypted with the app key. It finishes and prints the owner's temporary password.

A retry only ever empties that pharmacy's own database. It never drops a database, and never touches one outside the `<account>_ph_` prefix.

## Not working until DNS for `*.hivelabsbd.com` exists

These point at the pharmacy's own address, `<code>.hivelabsbd.com`:
- pharmacy websites
- online-payment callbacks
- courier webhooks
- signed file links

Keep online payments and couriers off until a wildcard subdomain or the VPS is in place. The POS, stock, sales and the rider app work without it.
