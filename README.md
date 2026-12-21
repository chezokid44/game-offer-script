# Games on Offer Script

Tracks games on Steam and GOG and displays them when they are on offer.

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
