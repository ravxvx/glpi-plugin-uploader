<?php

/**
 * Plugin Uploader - upload page (Setup > Plugins > Plugin Uploader).
 *
 * Actions (POST "action"):
 *   upload          install / update from an uploaded archive (default)
 *   gh_install      install / update from a GitHub repository
 *   gh_check        ask GitHub for the newest commit of every linked plugin
 *   gh_update       update one linked plugin
 *   gh_update_all   update every linked plugin that has a newer commit
 *   gh_unlink       forget the GitHub link of a plugin (files stay)
 *   gh_token        save / clear the optional GitHub token
 * GET ?finish=1 runs GLPI's Update + Enable for plugins that were active before.
 */

use GlpiPlugin\Pluginupload\GitHub;
use GlpiPlugin\Pluginupload\Installer;

Session::checkRight('config', UPDATE);

// GLPI 12+: installing code is a sensitive action - ask for the password again (same as the Plugins page)
if (class_exists(\Glpi\Security\ReAuth\ReAuthManager::class)) {
    \Glpi\Security\ReAuth\ReAuthManager::getInstance()->checkReAuthenticationOrRedirect();
}

global $CFG_GLPI;
$self    = $CFG_GLPI['root_doc'] . '/plugins/pluginupload/front/upload.php';
$plugins = $CFG_GLPI['root_doc'] . '/front/plugin.php';

$flash = static function (string $msg, int $type = INFO): void {
    Session::addMessageAfterRedirect(htmlescape($msg), false, $type);
};

/**
 * After files were replaced: plugins that were active get Update + Enable in
 * the next request; new plugins wait for the admin on the Plugins page.
 */
$afterInstall = static function (array $installers) use ($self, $plugins, $flash): void {
    $pending = [];
    $needsClick = false;
    foreach ($installers as $inst) {
        /** @var Installer $inst */
        $msg = sprintf('Plugin "%s" %s installed from GitHub.', $inst->plugin_name, $inst->plugin_version);
        foreach ($inst->notes as $note) {
            $msg .= ' ' . $note;
        }
        $flash($msg);
        if ($inst->previous_state === Plugin::ACTIVATED && $inst->plugin_key !== GitHub::SELF_KEY) {
            $pending[] = $inst->plugin_key;
        } else {
            $needsClick = true;
        }
    }
    if ($pending !== []) {
        $_SESSION['pluginupload_finish'] = array_values(array_unique(array_merge(
            $_SESSION['pluginupload_finish'] ?? [],
            $pending
        )));
        if (!$needsClick) {
            Html::redirect($self . '?finish=1');
        }
    }
    if ($needsClick) {
        $flash('Now click Install / Update and then Enable for the plugins marked on this page.');
        Html::redirect($plugins);
    }
    Html::redirect($self);
};

// ---------------------------------------------------------------- finish step
if (isset($_GET['finish'])) {
    $keys = $_SESSION['pluginupload_finish'] ?? [];
    unset($_SESSION['pluginupload_finish']);
    if ($keys !== []) {
        $res = GitHub::finishUpdates($keys);
        if ($res['done'] !== []) {
            $flash('Updated and enabled: ' . implode(', ', $res['done']) . '.');
        }
        if ($res['failed'] !== []) {
            $flash('Could not finish the update of: ' . implode(', ', $res['failed'])
                . '. Open Setup > Plugins and click Update / Enable.', WARNING);
        }
    }
    Html::redirect($self);
}

// ---------------------------------------------------------------- POST actions
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? 'upload');

    switch ($action) {
        case 'gh_install':
            $repo = GitHub::parseRepo((string) ($_POST['repo'] ?? ''));
            $ref  = trim((string) ($_POST['ref'] ?? ''));
            if ($repo === null || !GitHub::validRef($ref)) {
                $flash('Enter a GitHub repository like owner/name or its https://github.com/... link.', ERROR);
                Html::redirect($self);
            }
            $res = GitHub::installFromRepo($repo, $ref);
            if (isset($res['error'])) {
                $flash($res['error'], ERROR);
                Html::redirect($self);
            }
            $afterInstall([$res['installer']]);
            break;

        case 'gh_check':
            $errors = GitHub::checkAll();
            foreach ($errors as $err) {
                $flash($err, WARNING);
            }
            if ($errors === []) {
                $flash('Checked GitHub for new versions.');
            }
            Html::redirect($self);
            break;

        case 'gh_update':
        case 'gh_update_all':
            $sources = GitHub::getSources();
            if ($action === 'gh_update') {
                $key = (string) ($_POST['key'] ?? '');
                $keys = isset($sources[$key]) ? [$key] : [];
            } else {
                // The Uploader itself is skipped: replacing it mid-run would stop this page.
                $keys = array_values(array_filter(array_keys($sources), static fn ($k) => $k !== GitHub::SELF_KEY));
            }
            $installed = [];
            $unchanged = [];
            foreach ($keys as $key) {
                $src = $sources[$key];
                $res = GitHub::installFromRepo($src['repo'], $src['ref'], $action === 'gh_update_all', $key);
                if (isset($res['error'])) {
                    $flash($key . ': ' . $res['error'], ERROR);
                } elseif (!empty($res['unchanged'])) {
                    $unchanged[] = $key;
                } else {
                    $installed[] = $res['installer'];
                }
            }
            if ($unchanged !== []) {
                $flash('Already up to date: ' . implode(', ', $unchanged) . '.');
            }
            if ($installed === []) {
                Html::redirect($self);
            }
            $afterInstall($installed);
            break;

        case 'gh_unlink':
            $sources = GitHub::getSources();
            unset($sources[(string) ($_POST['key'] ?? '')]);
            GitHub::saveSources($sources);
            $flash('GitHub link removed. The plugin files were not changed.');
            Html::redirect($self);
            break;

        case 'gh_token':
            if (!empty($_POST['clear_token'])) {
                GitHub::saveToken('');
                $flash('GitHub token removed.');
            } elseif (trim((string) ($_POST['token'] ?? '')) !== '') {
                GitHub::saveToken((string) $_POST['token']);
                $flash('GitHub token saved.');
            }
            Html::redirect($self);
            break;

        default: // upload
            $installer = new Installer();
            $error     = $installer->installFromUpload($_FILES['plugin'] ?? []);

            if ($error !== null) {
                $flash($error, ERROR);
                Html::redirect($self);
            }

            $msg = sprintf(
                'Plugin "%s" %s uploaded. Now click Install / Update and then Enable on this page.',
                $installer->plugin_name,
                $installer->plugin_version
            );
            foreach ($installer->notes as $note) {
                $msg .= ' ' . $note;
            }
            $flash($msg);
            Html::redirect($plugins);
    }
}

// ---------------------------------------------------------------- page
Html::header('Plugin Uploader', '', 'config', 'plugin');

$e       = static fn(string $s): string => htmlescape($s);
$limit   = min(
    (int) Toolbox::return_bytes_from_ini_vars((string) ini_get('upload_max_filesize')),
    (int) Toolbox::return_bytes_from_ini_vars((string) ini_get('post_max_size'))
);
$limitMb = $limit > 0 ? round($limit / 1048576, 1) . ' MB' : '?';
$dir     = GLPI_MARKETPLACE_DIR;
$canWrite = is_dir($dir) && is_writable($dir);
$csrf    = static fn(): string => '<input type="hidden" name="_glpi_csrf_token" value="' . htmlescape(Session::getNewCSRFToken()) . '">';
$sources = GitHub::getSources();
$hasToken = GitHub::getToken() !== '';

echo '<div class="container-fluid" style="max-width: 900px">';

if (!$canWrite) {
    echo '<div class="alert alert-danger mt-3"><b>GLPI cannot write to ' . $e($dir) . '.</b> '
        . 'Run once on the server: <code>chown -R www-data:www-data ' . $e($dir) . '</code></div>';
}

// ---- Upload card
echo <<<HTML
  <div class="card mt-3">
    <div class="card-header"><h3 class="card-title"><i class="ti ti-upload me-2"></i>Upload a GLPI plugin</h3></div>
    <div class="card-body">
      <form method="post" action="{$e($self)}" enctype="multipart/form-data">
        <input type="hidden" name="action" value="upload">
        {$csrf()}
        <div class="mb-3">
          <label class="form-label" for="pu_file">Plugin archive (.zip, .tar.gz, .tgz)</label>
          <input class="form-control" type="file" id="pu_file" name="plugin" accept=".zip,.tgz,.gz,.bz2,.tar" required>
          <div class="form-hint">New plugins are added, existing ones are updated (same folder name). Max size: {$e($limitMb)}.</div>
        </div>
        <button type="submit" class="btn btn-primary"><i class="ti ti-upload me-1"></i>Upload</button>
        <a class="btn btn-outline-secondary ms-2" href="{$e($plugins)}">Back to Plugins</a>
      </form>
      <div class="alert alert-warning mt-4 mb-0">
        <div><b>Only upload plugins you trust</b> (your own code, GitHub releases of known plugins, GLPI Marketplace).
        A plugin runs with full access to GLPI and its database.</div>
      </div>
    </div>
  </div>
HTML;

// ---- GitHub card
$tokenState = $hasToken
    ? '<span class="badge bg-green-lt">Token saved</span>'
    : '<span class="badge bg-secondary-lt">No token (public repositories only, 60 GitHub requests per hour)</span>';
echo <<<HTML
  <div class="card mt-3">
    <div class="card-header"><h3 class="card-title"><i class="ti ti-brand-github me-2"></i>Install from GitHub</h3></div>
    <div class="card-body">
      <form method="post" action="{$e($self)}">
        <input type="hidden" name="action" value="gh_install">
        {$csrf()}
        <div class="row g-2">
          <div class="col-md-7">
            <label class="form-label" for="pu_repo">Repository</label>
            <input class="form-control" type="text" id="pu_repo" name="repo" placeholder="owner/repository or https://github.com/owner/repository" required>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="pu_ref">Branch or tag</label>
            <input class="form-control" type="text" id="pu_ref" name="ref" placeholder="default branch">
          </div>
          <div class="col-md-2 d-flex align-items-end">
            <button type="submit" class="btn btn-primary w-100"><i class="ti ti-download me-1"></i>Install</button>
          </div>
        </div>
        <div class="form-hint mt-2">The plugin can be at the top of the repository or in a sub-folder. GLPI remembers the repository, so later updates take one click.</div>
      </form>

      <details class="mt-3">
        <summary class="text-muted">GitHub token (for private repositories) {$tokenState}</summary>
        <form method="post" action="{$e($self)}" class="mt-2">
          <input type="hidden" name="action" value="gh_token">
          {$csrf()}
          <div class="input-group">
            <input class="form-control" type="password" name="token" autocomplete="off" placeholder="Fine-grained token with read access to Contents">
            <button type="submit" class="btn btn-outline-primary">Save</button>
            <button type="submit" name="clear_token" value="1" class="btn btn-outline-danger">Remove</button>
          </div>
          <div class="form-hint">Stored encrypted in GLPI. Only needed for private repositories or many updates per hour.</div>
        </form>
      </details>
    </div>
  </div>
HTML;

// ---- Plugin list with GitHub status
$rows = Installer::listUploaded();
$known = array_column($rows, 'key');
// Plugins linked to GitHub but stored elsewhere (e.g. plugins/) still get a row.
foreach ($sources as $key => $src) {
    if (!in_array($key, $known, true)) {
        $rows[] = ['key' => $key, 'name' => $key, 'version' => '?', 'date' => ''];
    }
}

$updates = 0;
foreach ($sources as $key => $src) {
    if (($src['latest'] ?? '') !== '' && $src['latest'] !== $src['sha'] && $key !== GitHub::SELF_KEY) {
        $updates++;
    }
}

echo '<div class="card mt-3"><div class="card-header d-flex flex-wrap gap-2 align-items-center">'
    . '<h3 class="card-title me-auto">Plugins in ' . $e($dir) . '</h3>';
if ($sources !== []) {
    echo '<form method="post" action="' . $e($self) . '" class="d-inline"><input type="hidden" name="action" value="gh_check">' . $csrf()
        . '<button class="btn btn-sm btn-outline-secondary"><i class="ti ti-refresh me-1"></i>Check for updates</button></form>';
    echo '<form method="post" action="' . $e($self) . '" class="d-inline"><input type="hidden" name="action" value="gh_update_all">' . $csrf()
        . '<button class="btn btn-sm btn-primary"><i class="ti ti-cloud-download me-1"></i>Update all from GitHub'
        . ($updates > 0 ? ' <span class="badge bg-white text-primary ms-1">' . $updates . '</span>' : '')
        . '</button></form>';
}
echo '</div>';

if ($rows === []) {
    echo '<div class="card-body text-muted">None yet.</div>';
} else {
    usort($rows, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
    echo '<div class="table-responsive"><table class="table table-sm table-striped mb-0 align-middle"><thead><tr>'
        . '<th>Name</th><th>Folder</th><th>Version</th><th>Files date</th><th>GitHub</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $src = $sources[$r['key']] ?? null;
        $gh = '<span class="text-muted">-</span>';
        $actions = '';
        if ($src !== null) {
            $url    = 'https://github.com/' . $src['repo'] . ($src['ref'] !== '' ? '/tree/' . $src['ref'] : '');
            $commit = substr($src['sha'], 0, 7);
            $gh = '<a href="' . $e($url) . '" target="_blank" rel="noopener">' . $e($src['repo']) . '</a>'
                . ($src['ref'] !== '' ? ' <code>' . $e($src['ref']) . '</code>' : '')
                . '<div class="small text-muted">commit ' . $e($commit) . '</div>';
            if (($src['latest'] ?? '') !== '' && $src['latest'] !== $src['sha']) {
                $gh .= '<span class="badge bg-orange-lt">New version available</span>';
            } elseif (($src['checked'] ?? '') !== '') {
                $gh .= '<span class="badge bg-green-lt">Up to date</span> <span class="small text-muted">' . $e($src['checked']) . '</span>';
            }
            $keyInput = '<input type="hidden" name="key" value="' . $e($r['key']) . '">' . $csrf();
            $actions = '<form method="post" action="' . $e($self) . '" class="d-inline"><input type="hidden" name="action" value="gh_update">'
                . $keyInput . '<button class="btn btn-sm btn-outline-primary" title="Download the newest version from GitHub"><i class="ti ti-cloud-download"></i> Update</button></form> '
                . '<form method="post" action="' . $e($self) . '" class="d-inline"><input type="hidden" name="action" value="gh_unlink">'
                . $keyInput . '<button class="btn btn-sm btn-ghost-secondary" title="Forget the GitHub link (files stay)"><i class="ti ti-unlink"></i></button></form>';
        }
        echo '<tr><td>' . $e($r['name']) . '</td><td><code>' . $e($r['key']) . '</code></td><td>'
            . $e($r['version']) . '</td><td>' . $e($r['date']) . '</td><td>' . $gh . '</td><td class="text-nowrap">' . $actions . '</td></tr>';
    }
    echo '</tbody></table></div>';
    if (isset($sources[GitHub::SELF_KEY])) {
        echo '<div class="card-footer small text-muted">"Update all" skips Plugin Uploader itself: update it with its own Update button, then click Update / Enable on the Plugins page.</div>';
    }
}
echo '</div></div>';

Html::footer();
