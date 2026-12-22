# Install and update

All versions need PHP 8.3 or newer. Download the zip for yours from the
[Releases page](https://github.com/chezokid44/game-offer-script/releases).

Each install has its own game list. Offers are hidden once their price is more
than 24 hours old, so automatic checks must be running.

## Standalone

1. Unzip it and upload the `game-offers` folder to your site.
2. Make sure the web server can write to `game-offers/data`.
3. Straight away, open `https://your-site/game-offers/install.php` and choose a login and a database. Until you do, anyone who finds that page could. SQLite needs no setup; MySQL and MariaDB also work.
4. Log in at `admin.php` and add your games.
5. Open **Settings** and add the cron job shown there.

Visitors see the offers at `https://your-site/game-offers/`.

**Private files.** On Apache, the included `.htaccess` blocks the `data` folder. On
nginx, add `location ~ /game-offers/(data|lib)/ { deny all; }`. The SQLite file also
has a long random name.

**Update.** Copy the `data` folder somewhere safe, then upload the new files over the
old ones. The zip never contains your settings or games.

**Forgotten password.** Run `php cli.php reset-password` on the server. `php cli.php`
lists the other commands.

## WordPress

Needs WordPress 7.0 or newer.

1. Go to **Plugins, Add Plugin, Upload Plugin**, choose the zip and activate it.
2. Open **Game Offers** in the admin menu and add your games.
3. Add the **Game Offers** block to a page, or use the shortcode:

   `[game_offers store="steam" sort="price" limit="6" layout="list" filters="no"]`

   Every option can be left out. `sort` is `discount`, `price` or `name`; `layout` is `cards` or `list`.

WordPress only runs scheduled work when someone visits. For a quiet site, **Settings**
shows a cron job to add.

**Update.** Upload the new zip the same way and choose to replace the current version.
Deleting the plugin deletes its games and prices.

## Joomla

Needs Joomla 5 or 6 with MySQL or MariaDB.
Joomla 5 itself runs on older PHP, so check that yours is on 8.3 under **System, System Information**.

1. Go to **System, Install, Extensions** and upload the zip. It installs the component, the module and the scheduled price check together.
2. Open **Components, Game Offers** and add your games.
3. Go to **Content, Site Modules**, open **Game Offers**, choose a position and pages, and publish it.

Joomla only runs scheduled tasks when someone visits. For a quiet site, **Settings**
shows a cron job to add.

**Update.** Install the new zip over the old one. Uninstalling the package deletes its
games and prices.

## Affiliate links

In **Settings, Affiliate links**, tick the box for GOG and paste your affiliate link.
Visitors then go through it to the page of the game they chose, and a note under the
offers says the links are affiliate links. Admin pages always link straight to the store.

These kinds of link work:

- the tracking link from Adtraction, the network GOG uses, such as `https://go.adt256.com/t/t?a=1578845458&as=1234567890&t=2&tk=1`
- GOG's short form, such as `https://af.gog.com/?as=1234567890`
- any other `https://` link, with `{url}` where the address of the game belongs

Some ad blockers stop affiliate links from opening.
