# Adaptive Feed Order for FreshRSS

Rank articles across your FreshRSS subscriptions using keyword rules and words that recur in the titles of starred articles. Bump an article to the top or move matches for a phrase farther down the list, all without losing your place.

![FreshRSS Priority view with one bumped article and Mix sources enabled](assets/priority.png)

## Install

Requires FreshRSS 1.31.

### Docker

Run this on the Docker host with `curl` installed. It assumes a running container named `freshrss` with `tar` available inside it.

```sh
curl -fsSL "https://github.com/MohamedElashri/\
FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.tar.gz" |
  docker exec -i freshrss tar -xzf - \
    -C /var/www/FreshRSS/extensions --strip-components=1 \
    FreshRSS-Adaptive-Feed-Order-main/xExtension-AdaptiveFeedOrder
```

If your container has a different name, replace `freshrss` after `docker exec -i`. If FreshRSS uses a custom extensions directory, replace the path after `-C` with the path **inside the container**. Mount that directory as a volume to keep the extension when you recreate the container.

### Non-Docker

Run this from the FreshRSS installation directory with `curl`, `tar`, and write access to `extensions/`.

```sh
curl -fsSL "https://github.com/MohamedElashri/\
FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.tar.gz" |
  tar -xzf - -C extensions --strip-components=1 \
    FreshRSS-Adaptive-Feed-Order-main/xExtension-AdaptiveFeedOrder
```

If you run the command from another directory or use a custom extensions directory, replace `extensions` after `-C` with the full path to your extensions directory.

Both commands download the current `main` branch from GitHub. The last argument selects the extension folder inside that archive.

### Manual ZIP install

1. [Download the ZIP](https://github.com/MohamedElashri/FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.zip) and extract it.
2. Open `FreshRSS-Adaptive-Feed-Order-main` and copy `xExtension-AdaptiveFeedOrder` into your FreshRSS extensions directory. The copied folder should contain `extension.php` and `metadata.json` directly. If you set `THIRDPARTY_EXTENSIONS_PATH`, use that directory. [FreshRSS extension installation guide](https://freshrss.github.io/FreshRSS/en/admins/15_extensions.html#how-to-install)

For Docker, copy the folder into the host directory mounted for extensions, or run this from inside the extracted archive folder. Use your container name and its extensions path.

```sh
docker cp xExtension-AdaptiveFeedOrder \
  freshrss:/var/www/FreshRSS/extensions/
```

## Use

Enable **Adaptive Feed Order** under **Configuration → Extensions**, then open **Priority** in Normal or Reader view.

- Set a default order and add rules such as `+ CUDA` or `- product announcement` in extension settings. You can override the order in each feed’s settings.
- **Bump** moves an article to the top. **Why?** shows what affected its rank. In the same panel, **Less like this** previews which articles match a phrase before you lower it for one feed or all feeds. **Mix sources** brings more publishers into the top results.
- To move what the extension has learned, choose **Download learning JSON** in extension settings. On the new install, **Import learning JSON** merges the exported titles with any local starred titles and recalculates the weights. This works even on a fresh install.

## License

[GNU Affero General Public License v3.0 or later](LICENSE).
