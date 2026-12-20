# Allowance ledger

A shared allowance tracker for kids, built for ordinary PHP hosting such as DreamHost shared hosting. Each kid gets a weekly allowance that is split into Spend, Save and Share jars. You can also enter opening balances, add extra money and withdraw from a chosen jar. Two parents (or more) sign in with their own usernames and passwords. A parent can also give each kid a sign-in (in the kid's Edit dialog) so they can see their own jars and history without being able to change anything.

## Files

| File | What it does |
| --- | --- |
| `index.html` | The page you open in a browser |
| `api.php` | Sign-in and saving; the page talks to this |
| `lib.php` | Database setup and the weekly payday logic |
| `cron.php` | Posts paydays; run daily by a cron job |
| `make-password.php` | Makes a password hash for `config.php` |
| `deploy.sh` | Copies the committed code to justincoyne.com/allowance over SSH |
| `config.sample.php` | Copy to `config.php` (time zone, users, database) |
| `.htaccess` | Blocks web access to everything except the page and the API, redirects to HTTPS, and sets security headers |
| `claude-artifact.html` | The original version built for Claude artifacts (not used here, and not reachable on the server) |

Needs PHP 8.0 or newer with PDO SQLite (DreamHost includes it), or MySQL if you'd rather.

## Set up on DreamHost

1. **PHP and HTTPS.** In the DreamHost panel, open **Websites → Manage Websites** and choose your domain. Make sure it's set to PHP 8.x and has an HTTPS certificate (the free Let's Encrypt one is fine). Do this before opening the site: `.htaccess` redirects every request to HTTPS.
2. **Put the files on the server.** SSH in (your user needs shell access, set under **Users**) and clone the repo into a folder in the site:
   ```sh
   cd ~/example.com
   git clone https://github.com/jcoyne/allowance-ledger.git allowance
   cd allowance
   ```
   Or, from your own computer, run `./deploy.sh`. It copies the committed code over SSH (run `./deploy.sh -n` first to preview), then SSH in and `cd` to the folder for the next step. You can also upload the files with SFTP.
3. **Create the config.**
   ```sh
   cp config.sample.php config.php
   php make-password.php      # run once for each parent, then copy each hash
   nano config.php            # set usernames, paste the hashes, check the time zone
   chmod 600 config.php
   ```
   If `php` is an old version on the command line, use the full path, for example `/usr/local/php83/bin/php`.
4. **Open it** at `https://example.com/allowance/` and sign in. The SQLite database is created at `data/ledger.sqlite` on first use.
5. **Schedule paydays.** In the panel, open **Advanced → Cron Jobs → Add New Cron Job**, run it as your shell user, and set it to run **daily** (just after midnight works) with this command:
   ```sh
   php /home/YOUR_USER/example.com/allowance/cron.php
   ```
   The page also posts any missed paydays whenever someone opens it, so a skipped cron run doesn't lose a week.

To update later: `cd ~/example.com/allowance && git pull`, or commit and run `./deploy.sh`. The script never sends, changes or deletes `config.php` or `data/` on the server.

## How it works

- Payments are split by the kid's percentages. Any rounding remainder goes to Save, so the three parts always add up to the amount exactly.
- A weekly payment has the id `auto-{kid}-{date}`, so it is never posted twice. Deleting one marks it skipped, so it isn't added back.
- Changing the allowance amount or payday applies from today on. Past payments don't change.
- Withdrawals can't take a jar below $0 (the server checks this too).
- Parents sign in with the accounts in `config.php`. Kids' sign-ins are kept in the `kid_logins` table, with hashed passwords. A kid only gets their own jars and history from the server, and any change they try is refused. Changing or clearing a kid's username signs them out; changing only the password does not.
- Data lives in `kids` and `txns` (plus `login_failures` for the sign-in lockout and `kid_logins`). Amounts are stored as whole cents.
- After 10 failed sign-ins in 15 minutes from one IP address, or for one username, sign-in is refused until the oldest of those is 15 minutes old. These attempts are kept in a `login_failures` table. A successful sign-in clears them.

## Backups

Copy `data/ledger.sqlite` (with the site idle) or run `sqlite3 data/ledger.sqlite ".backup ~/ledger-backup.sqlite"`.
