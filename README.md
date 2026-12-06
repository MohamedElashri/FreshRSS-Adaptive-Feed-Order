# Adaptive Feed Order for FreshRSS

Rank articles across your FreshRSS subscriptions using keyword rules and words that recur in the titles of starred articles. Bump an article to the top or move matches for a phrase farther down the list, all without losing your place.

![FreshRSS Priority view with one bumped article and Mix sources enabled](assets/priority.png)

## Install

Requires FreshRSS 1.31.

**Docker**

Run on the Docker host with a container named `freshrss`.

```sh
curl -fsSL "https://github.com/MohamedElashri/\
FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.tar.gz" |
  docker exec -i freshrss tar -xzf - \
    -C /var/www/FreshRSS/extensions --strip-components=1 \
    FreshRSS-Adaptive-Feed-Order-main/xExtension-AdaptiveFeedOrder
```

**Non-Docker**

Run from the FreshRSS installation directory.

```sh
curl -fsSL "https://github.com/MohamedElashri/\
FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.tar.gz" |
  tar -xzf - -C extensions --strip-components=1 \
    FreshRSS-Adaptive-Feed-Order-main/xExtension-AdaptiveFeedOrder
```

If you use a custom extensions directory, substitute its path. In Docker, mount the extensions directory as a volume to keep the extension when you recreate the container.

## Use

Enable **Adaptive Feed Order** under **Configuration → Extensions**, then open **Priority** in Normal or Reader view.

- Set a default order and add rules such as `+ CUDA` or `- product announcement` in extension settings. You can override the order in each feed’s settings.
- **Bump** moves an article to the top. **Why?** shows what affected its rank. In the same panel, **Less like this** previews which articles match a phrase before you lower it for one feed or all feeds. **Mix sources** brings more publishers into the top results.
- To move what the extension has learned, choose **Download learning JSON** in extension settings. On the new install, **Import learning JSON** merges the exported titles with any local starred titles and recalculates the weights. This works even on a fresh install.

## License

[GNU Affero General Public License v3.0 or later](LICENSE).
