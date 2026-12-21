# Games on Offer Script

Tracks games on Steam and GOG and displays them when they are on offer. There is a
standalone version, a WordPress plugin and a Joomla package, all with the same admin
section. See [how to install each one](docs/install.md).

Prices come from the stores' own public feeds. Neither feed is officially documented,
so a store could change it without notice. Problems are shown next to each game in the
admin.

## Test builds

Every pull request gets its own pre-release, tagged `pr-<number>`, on the
[Releases page](https://github.com/chezokid44/game-offer-script/releases). It holds
one installable zip for each version of the script, and is replaced on every push
to the pull request.

| Folder | Zip |
| --- | --- |
| `standalone/` | `game-offers-standalone-<version>.zip` |
| `wordpress/` | `game-offers-wordpress-<version>.zip` |
| `joomla/` | `game-offers-joomla-<version>.zip` |

- A zip is built once its folder contains files. The shared `engine/` folder is copied into each.
- `joomla/` needs a `pkg_*.xml` manifest, with each extension in its own folder under `joomla/packages/`.
- The version number comes from the `VERSION` file.
- To build the zips yourself, run `scripts/build-zips.sh 0.1.0`. They are saved in `dist/`.
- `@VERSION@` in an `.xml`, `.php` or `.json` file is replaced with the version when a zip is built.

## Development

- `engine/` has the price checks, offer rules, admin pages and public list. The other folders only connect it to their platform's login, database and scheduler.
- To add a store, implement `engine/src/Store/Store.php` and list it in `engine/src/Engine.php`.
- Run the tests with `composer install` and `composer test`.
- To run the standalone version from the repository, use `php -S localhost:8080` in the repository folder and open `/standalone/`.
