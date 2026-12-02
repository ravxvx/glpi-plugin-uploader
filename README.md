# GLPI Plugin Uploader

Install and update GLPI plugins **from the browser** – by uploading a `.zip` / `.tar.gz` file or **straight from GitHub** – no SSH, no `docker cp`.

Tested on **GLPI 12.0.1** (works on GLPI 11.0+ / 12.x, PHP 8.2+).

![Upload page](screenshots/upload.png)

**Download:** [`pluginupload-1.1.0.tar.gz`](https://github.com/ravxvx/glpi-plugin-uploader/raw/main/dist/pluginupload-1.1.0.tar.gz) – ready to upload in GLPI Plugin Uploader or to extract into the GLPI plugins folder.

## Features

- Upload `.zip`, `.tar.gz`, `.tgz`, `.tar.bz2` or `.tar`
- **New plugins are added, existing ones are updated** (same plugin folder)
- Detects the plugin automatically from `setup.php`, also in GitHub archives (`myplugin-main/` is installed as `myplugin`)
- Installs into GLPI's `marketplace` folder – the same place the official GLPI Marketplace uses, so plugins survive Docker image updates when that folder is a volume
- Registers the plugin in GLPI, so it appears at once in **Setup → Plugins** ready for **Install / Enable**
- Shows the list of plugins in the marketplace folder with versions

### Install and update from GitHub

![Install from GitHub](screenshots/github.png)

- Paste a repository (`owner/name` or its `https://github.com/...` link) and optionally a branch or tag, then click **Install**. The plugin can be at the top of the repository or in a sub-folder.
- GLPI remembers where each plugin came from. The plugin list shows the repository, the installed commit and whether a newer one exists (**Check for updates**).
- **Update** downloads the newest commit of one plugin; **Update all from GitHub** updates every linked plugin that changed.
- Plugins that were **enabled** before the update are updated and enabled again automatically (GLPI's own *Update* + *Enable*, run in a fresh request so the new migration code is used). New plugins still wait for you to click **Install / Enable** on the Plugins page.
- "Update all" skips Plugin Uploader itself; update it with its own **Update** button and then click *Update / Enable* on the Plugins page.
- Private repositories: save a GitHub fine-grained token with read access to *Contents*. GLPI stores it encrypted. Without a token GitHub allows 60 requests per hour.
- Uses GLPI's proxy settings (Setup → General → System). The GLPI server needs HTTPS access to `api.github.com` and `codeload.github.com`.

![After upload](screenshots/after-upload.png)

## Security

- Only users with **Setup → General → Update** rights (Super-Admin) can open the page
- On GLPI 12 the page asks for the **password again** (GLPI's "Sensitive area" re-authentication), like the core Plugins page

  ![Re-authentication](screenshots/reauth.png)
- Archives with unsafe paths (`../`, absolute paths) are refused, symlinks are never copied
- A plugin runs with full access to GLPI – **only upload plugins you trust**. The same goes for GitHub repositories: anyone who can push to a linked repository can change the code your GLPI runs on the next update.

## Installation (once, by SSH)

```bash
cd /var/www/glpi/marketplace
tar xzf pluginupload-1.1.0.tar.gz
chown -R www-data:www-data /var/www/glpi/marketplace
```

**Docker (glpi/glpi image):**

```bash
tar xzf pluginupload-1.1.0.tar.gz
docker exec -u root <container> mkdir -p /var/www/glpi/marketplace
docker cp pluginupload <container>:/var/www/glpi/marketplace/pluginupload
docker exec -u root <container> chown -R www-data:www-data /var/www/glpi/marketplace
```

Then **Setup → Plugins → Plugin Uploader → Install → Enable**. Open the upload page with the wrench icon.

From now on, upload new plugins and updates in the browser – including new versions of the Uploader itself.

## Requirements

- The `marketplace` folder must be writable by the web server user (the page shows the exact command if it is not)
- PHP upload limit (`upload_max_filesize`, `post_max_size`) big enough for your plugin archives – shown on the page

## License

GPLv2+
