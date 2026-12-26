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

**Update.** The admin says when there is a new version. Choose **Update now**, or tick
**Install new versions automatically** in **Settings**, which needs the cron job. Every file
of the script is replaced, so keep changes of your own elsewhere. The `data` folder, with
your settings and games, is left alone.

If the server does not let the script replace its own files, run `php cli.php update` as
the user who owns them, or do it by hand: copy the `data` folder somewhere safe, then
upload the new files over the old ones.

**Forgotten password.** Run `php cli.php reset-password` on the server. `php cli.php`
lists the other commands.

## WordPress

Needs WordPress 7.0 or newer.

1. Go to **Plugins, Add Plugin, Upload Plugin**, choose the zip and activate it.
2. Open **Game Offers** in the admin menu and add your games.
3. Add the **Game Offers** block to a page, or use the shortcode:

   `[game_offers store="steam" sort="price" limit="6" layout="cards" per_page="3" filters="no"]`

   Every option can be left out. `sort` is `discount`, `price` or `name`; `layout` is `cards` or `list`.
   `per_page` is how many cards go on each page, and `limit` is the most games to show in all.
   Without them, the choices in **Settings** are used.

WordPress only runs scheduled work when someone visits. For a quiet site, **Settings**
shows a cron job to add.

**Update.** New versions appear in **Game Offers** and on the **Plugins** page. Choose
**Update now**, or **Enable auto-updates** on the Plugins page.
Deleting the plugin deletes its games and prices.

## Joomla

Needs Joomla 5 or 6 with MySQL or MariaDB.
Joomla 5 itself runs on older PHP, so check that yours is on 8.3 under **System, System Information**.

1. Go to **System, Install, Extensions** and upload the zip. It installs the component, the module and two plugins together: the scheduled price check, and one that keeps the module working when Joomla's caching is on.
2. Open **Components, Game Offers** and add your games.
3. Go to **Content, Site Modules**, open **Game Offers**, choose a position and pages, and publish it.

With Joomla's caching on, a new offer can take until the cache expires to appear on the page. The filters
and the suggestion form still work, as long as the **System - Game Offers** plugin is on.

Joomla only runs scheduled tasks when someone visits. For a quiet site, **Settings**
shows a cron job to add.

**Update.** New versions appear in **Game Offers** and under **System, Update, Extensions**.
Choose **Update now** in Game Offers, or tick Game Offers in Joomla's list and choose
**Update**. In 0.1.7 and older the button only opens that list. Uninstalling the package
deletes its games and prices.

## Updating from 0.1.3 or older

These versions cannot update themselves. Install the newest zip by hand once: upload the
files over the old ones (standalone, keeping `data`), or install the zip over the current
version (WordPress and Joomla). After that, updates work as described above.

## Cards or a list

Choose how the offers look with **Show offers as** in **Settings**. A WordPress block,
shortcode or Joomla module can have its own choice, which is then used instead.

With cards, **Cards on each page** in **Settings** sets how many to show before visitors get
page links. It starts at 12, and 0 puts every card on one page. A block, shortcode or module
can have its own number. A list always shows everything on one page.

## Menu button on phones

On a site with a single page, the page with the offers hides the template's menu button (the three lines)
on phones and tablets, because its menu leads nowhere else. It shows again as soon as the menu has a link
to another page. This works with Joomla's own template and others built on Bootstrap, Helix Ultimate, and
WordPress block themes. Themes that build their menu another way keep their button.

## Genres

Visitors can choose a genre above the offers to see only the games in it. Only genres with a
game on offer are listed. On phones and tablets the store, genre and sort choices are lists that open
when tapped; on computers every choice is shown.

A new game gets its genres from Steam, or from GOG if Steam has none. To change them, choose
**Edit** next to the game, tick the ones you want and type any others under **Other genres**.

The **Genres** tab holds the list itself. Add a genre there, or choose **Edit** next to one to
rename it and tick the games in it. Renaming to a genre that already exists merges the two.
Updates from the stores follow your changes: a renamed genre keeps your name, and a deleted one
does not come back.

**Update genres from the stores**, above the game list, looks every game up again and adds any
genres it does not have yet. It never removes one, and it leaves games alone once you have
changed their genres yourself. To hand a game back to the stores, untick all its genres, save
it and update again. A long list can take more than one go; the message says when to choose the
button again.

## Suggestions from visitors

Visitors can choose **Suggest a game**, a button in the bottom right of any page that shows
the offers, and enter a name or a Steam or GOG link in the box that opens.
Suggestions wait in the **Suggestions** tab of the admin and are not shown to anyone else.
Choose **Review** to pick the right match at each store, then **Approve and add**. Choose
**Reject** to remove one. An approved game appears on the page once it is on offer.

One visitor can send 5 suggestions an hour, and up to 200 can wait at a time. To turn the
form off, untick **Let visitors suggest games** in **Settings**.

## Emails about suggestions and price changes

In **Email settings**, choose which emails you want. Both kinds are off until you turn them on.

- **Suggestions:** one email for each new suggestion from a visitor.
- **Price changes:** one email after each price check that finds a price that went up or down, listing every change. The first price of a new game, and prices after you switch country, are not counted as changes.

**Save and send a test** shows whether it works. If a later email cannot be sent, the admin
pages say why. That email is not sent again.

- **Standalone** sends through the web server, or through an SMTP server that you enter. SMTP is more likely to reach your inbox. The SMTP password is saved in the script's database, so use one made for this purpose if your provider offers it.
- **WordPress** sends them like its other emails, so an SMTP plugin applies to them too.
- **Joomla** uses the mail settings under **System, Global Configuration, Server**.

If your site moves to another address, save **Email settings** again so that the links in the emails are right.

## Discord alerts

The same alerts can go to a Discord channel, with emails or instead of them. All three
versions have this under **Discord settings**.

1. In Discord, open **Server Settings, Integrations, Webhooks**. You need permission to manage webhooks on that server.
2. Create a webhook, choose its channel, and choose **Copy Webhook URL**.
3. In **Discord settings**, paste it, tick the alerts you want and choose **Save and send a test**.

To use Discord only, untick both boxes in **Email settings**. To send price changes to another
channel, make a second webhook there and paste it under **Separate webhook for price changes**.

A check that finds many changes posts up to 5 messages, then says how many games it left out.
If a message cannot be sent, the admin pages say why. That message is not sent again.

Anyone who has the webhook's address can post to your channel, so the script does not show it
again after you save it. If it gets out, delete the webhook in Discord and make a new one.
If your site moves to another address, save **Discord settings** again so that the links are right.

## Backup and moving to another site

The **Backup** tab downloads one file with your games, price history, genres, waiting
suggestions and settings. The file works on all three versions, so you can move from the
standalone version to WordPress or Joomla, or the other way round.

1. On the old site, open **Backup** and choose **Download backup**.
2. Install Game Offers on the new site. It should be the same version or newer.
3. There, open **Backup**, choose the file, tick the box and choose **Restore backup**.
4. Choose **Check all prices now** on the **Games** tab. Offers stay hidden while their prices are more than 24 hours old.

Restoring replaces everything Game Offers has on that site. It does not add to it, and it
cannot be undone, so download a backup of that site first if you may want it back. If the file
cannot be used, nothing changes.

After a restore that worked you land on the **Games** tab. If you are still on **Backup**, it
did not go through, and the message at the top says why.

Some things belong to one site and are not in the file:

- the standalone version's login, cron job address, automatic update choice, **Send emails from** address and mail server, with its password
- Discord webhooks. The choice of alerts is in the file, so paste your webhook in **Discord settings** on the new site
- on WordPress and Joomla, the blocks, shortcodes and modules that show the offers

The file does hold your affiliate link and the address that email alerts go to, so keep it
private. If alerts are on, open **Email settings** on the new site and send a test.

## Affiliate links

In **Settings, Affiliate links**, tick the box for GOG and paste your affiliate link.
Visitors then go through it to the page of the game they chose, and a note under the
offers says the links are affiliate links. Admin pages always link straight to the store.

These kinds of link work:

- the tracking link from Adtraction, the network GOG uses, such as `https://go.adt256.com/t/t?a=1578845458&as=1234567890&t=2&tk=1`
- GOG's short form, such as `https://af.gog.com/?as=1234567890`
- any other `https://` link, with `{url}` where the address of the game belongs

Some ad blockers stop affiliate links from opening.
