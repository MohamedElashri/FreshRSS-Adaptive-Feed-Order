# Adaptive Feed Order for FreshRSS

Rank articles across your subscriptions using keyword rules and topics learned from your stars. Bump an article to the top, see what affected its rank, or lower a matching phrase without losing your place.

![FreshRSS Priority view with one bumped article and Mix sources enabled](assets/priority.png)

## Install

Requires FreshRSS 1.31. Run the command that matches your setup.

**Docker** · Run on the Docker host. The container is named `freshrss`.

```sh
curl -fsSL https://github.com/MohamedElashri/FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.tar.gz | docker exec -i freshrss tar -xzf - -C /var/www/FreshRSS/extensions --strip-components=1 FreshRSS-Adaptive-Feed-Order-main/xExtension-AdaptiveFeedOrder
```

**Non-Docker** · Run from the FreshRSS installation directory.

```sh
curl -fsSL https://github.com/MohamedElashri/FreshRSS-Adaptive-Feed-Order/archive/refs/heads/main.tar.gz | tar -xzf - -C extensions --strip-components=1 FreshRSS-Adaptive-Feed-Order-main/xExtension-AdaptiveFeedOrder
```

If you use a custom extensions directory, substitute its path. To retain an extension across Docker container recreation, mount the extensions directory as a volume.

## Use

Enable **Adaptive Feed Order** under **Configuration → Extensions**, then open **Priority** in Normal or Reader view.

- Set a default order and add rules such as `+ CUDA` or `- product announcement` in extension settings. Individual feeds can override the default.
- Use **Bump** to queue an article, **Why?** to see its ranking signals, and **Less like this** to preview and lower a phrase for one feed or all feeds. **Mix sources** brings more publishers into the top results.
- Use **Download learning JSON** and **Import learning JSON** in extension settings to carry learned preferences to another install. Import merges starred-title samples and rebuilds their weights without depending on local article IDs.

## License

[GNU Affero General Public License v3.0 or later](LICENSE).
