<?php

namespace GlpiPlugin\Pluginupload;

use Config;
use GLPIKey;
use Plugin;

/**
 * Install and update plugins straight from GitHub repositories.
 *
 * Each plugin installed from GitHub is remembered as a "source":
 *   plugin key => [repo, ref, sha, installed, latest, checked]
 * stored in GLPI's config table (context plugin:pluginupload), so the
 * plugin still needs no tables of its own.
 */
class GitHub
{
    public const API          = 'https://api.github.com';
    public const CONTEXT      = 'plugin:pluginupload';
    public const MAX_DOWNLOAD = 100 * 1024 * 1024;
    public const SELF_KEY     = 'pluginupload';

    /* ---------------------------------------------------------- settings */

    /** @return array<string, array{repo: string, ref: string, sha: string, installed: string, latest: string, checked: string}> */
    public static function getSources(): array
    {
        $conf = Config::getConfigurationValues(self::CONTEXT, ['sources']);
        $data = json_decode((string) ($conf['sources'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    public static function saveSources(array $sources): void
    {
        ksort($sources);
        Config::setConfigurationValues(self::CONTEXT, ['sources' => json_encode($sources)]);
    }

    public static function getToken(): string
    {
        $conf  = Config::getConfigurationValues(self::CONTEXT, ['github_token']);
        $value = (string) ($conf['github_token'] ?? '');
        if ($value !== '' && class_exists(GLPIKey::class)) {
            $plain = @(new GLPIKey())->decrypt($value);
            if (is_string($plain) && $plain !== '') {
                $value = $plain;
            }
        }
        return $value;
    }

    public static function saveToken(string $token): void
    {
        // Listed in $PLUGIN_HOOKS['secured_configs'], so GLPI stores it encrypted.
        Config::setConfigurationValues(self::CONTEXT, ['github_token' => trim($token)]);
    }

    /* ------------------------------------------------------------ inputs */

    /** Accepts "owner/repo", "https://github.com/owner/repo", ".git" URLs and deeper links. */
    public static function parseRepo(string $input): ?string
    {
        $input = trim($input);
        $input = preg_replace('#^(https?://)?(www\.)?github\.com/#i', '', $input) ?? '';
        $input = preg_replace('#^git@github\.com:#i', '', $input) ?? '';
        $parts = explode('/', trim($input, '/'));
        if (count($parts) < 2) {
            return null;
        }
        $owner = $parts[0];
        $repo  = preg_replace('/\.git$/i', '', $parts[1]) ?? '';
        if (!preg_match('/^[A-Za-z0-9-]{1,39}$/', $owner)
            || !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $repo)
            || $repo === '.' || $repo === '..') {
            return null;
        }
        return $owner . '/' . $repo;
    }

    public static function validRef(string $ref): bool
    {
        return $ref === '' || (bool) preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $ref) && !str_contains($ref, '..');
    }

    /* -------------------------------------------------------------- HTTP */

    /**
     * @return array{status: int, body: string, error: string}
     */
    private static function request(string $path, string $accept = 'application/vnd.github+json', $saveTo = null): array
    {
        global $CFG_GLPI;

        $ch = curl_init(self::API . $path);
        $headers = [
            'Accept: ' . $accept,
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: GLPI-Plugin-Uploader',
        ];
        $token = self::getToken();
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $opts = [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_FAILONERROR    => false,
        ];

        // HTTPS only, also after redirects (the zipball redirects to codeload.github.com).
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[CURLOPT_PROTOCOLS_STR]       = 'https';
            $opts[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $opts[CURLOPT_PROTOCOLS]       = CURLPROTO_HTTPS;
            $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        // Use GLPI's proxy settings (Setup > General > System > Proxy), if any.
        if (!empty($CFG_GLPI['proxy_name'])) {
            $opts[CURLOPT_PROXY] = $CFG_GLPI['proxy_name'] . ':' . (int) ($CFG_GLPI['proxy_port'] ?? 8080);
            if (!empty($CFG_GLPI['proxy_user'])) {
                $pass = (string) ($CFG_GLPI['proxy_passwd'] ?? '');
                if ($pass !== '' && class_exists(GLPIKey::class)) {
                    $pass = (string) (@(new GLPIKey())->decrypt($pass) ?? '');
                }
                $opts[CURLOPT_PROXYUSERPWD] = $CFG_GLPI['proxy_user'] . ':' . $pass;
            }
        }

        if ($saveTo !== null) {
            $opts[CURLOPT_FILE]             = $saveTo;
            $opts[CURLOPT_NOPROGRESS]       = false;
            $opts[CURLOPT_XFERINFOFUNCTION] = static fn ($ch, $dlTotal, $dlNow) => $dlNow > self::MAX_DOWNLOAD ? 1 : 0;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);

        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = $body === false ? curl_error($ch) : '';
        curl_close($ch);

        return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error];
    }

    private static function httpError(array $r, string $repo): string
    {
        if ($r['error'] !== '') {
            return 'Cannot reach GitHub from the GLPI server: ' . $r['error'];
        }
        return match ($r['status']) {
            401     => 'GitHub refused the token. Check or remove the GitHub token.',
            403     => 'GitHub refused the request (rate limit or no access). Adding a GitHub token helps.',
            404     => 'Repository or branch not found: ' . $repo . '. For a private repository, add a GitHub token.',
            422     => 'Branch or tag not found: ' . $repo . '.',
            default => 'GitHub answered with HTTP ' . $r['status'] . '.',
        };
    }

    /**
     * Latest commit of a branch / tag (default branch when $ref is empty).
     *
     * @return array{sha?: string, ref?: string, error?: string}
     */
    public static function resolve(string $repo, string $ref): array
    {
        if ($ref === '') {
            $r = self::request('/repos/' . $repo);
            if ($r['status'] !== 200) {
                return ['error' => self::httpError($r, $repo)];
            }
            $ref = (string) (json_decode($r['body'], true)['default_branch'] ?? '');
            if ($ref === '') {
                return ['error' => 'Could not read the default branch of ' . $repo . '.'];
            }
        }
        $r = self::request('/repos/' . $repo . '/commits/' . rawurlencode($ref), 'application/vnd.github.sha');
        if ($r['status'] !== 200 || !preg_match('/^[0-9a-f]{40}$/', trim($r['body']))) {
            return ['error' => self::httpError($r, $repo . ' (' . $ref . ')')];
        }
        return ['sha' => trim($r['body']), 'ref' => $ref];
    }

    /**
     * Download and install one commit of a repository.
     *
     * @return array{installer?: Installer, error?: string}
     */
    public static function installCommit(string $repo, string $sha): array
    {
        $tmp = GLPI_TMP_DIR . '/pluginupload_gh_' . bin2hex(random_bytes(6)) . '.zip';
        $fh  = @fopen($tmp, 'wb');
        if ($fh === false) {
            return ['error' => 'Cannot write a temporary file in ' . GLPI_TMP_DIR . '.'];
        }
        $r = self::request('/repos/' . $repo . '/zipball/' . $sha, 'application/vnd.github+json', $fh);
        fclose($fh);

        if ($r['status'] !== 200) {
            @unlink($tmp);
            return ['error' => $r['error'] !== '' && str_contains($r['error'], 'aborted')
                ? 'The repository archive is bigger than 100 MB.'
                : self::httpError($r, $repo)];
        }

        $installer = new Installer();
        $error     = $installer->installFromFile($tmp, 'zip');
        @unlink($tmp);
        return $error !== null ? ['error' => $error] : ['installer' => $installer];
    }

    /**
     * Install or update a plugin from GitHub and remember where it came from.
     *
     * @return array{installer?: Installer, error?: string, unchanged?: bool}
     */
    public static function installFromRepo(string $repo, string $ref, bool $skipIfCurrent = false, ?string $expectedKey = null): array
    {
        $head = self::resolve($repo, $ref);
        if (isset($head['error'])) {
            return $head;
        }

        $sources = self::getSources();
        if ($skipIfCurrent && $expectedKey !== null && ($sources[$expectedKey]['sha'] ?? '') === $head['sha']) {
            $sources[$expectedKey]['latest']  = $head['sha'];
            $sources[$expectedKey]['checked'] = date('Y-m-d H:i');
            self::saveSources($sources);
            return ['unchanged' => true];
        }

        $result = self::installCommit($repo, $head['sha']);
        if (isset($result['error'])) {
            return $result;
        }
        $key = $result['installer']->plugin_key;
        if ($expectedKey !== null && $key !== $expectedKey) {
            $result['installer']->notes[] = sprintf(
                'Note: the repository now contains the plugin "%s", not "%s".',
                $key,
                $expectedKey
            );
        }

        $now = date('Y-m-d H:i');
        $sources = self::getSources();
        $sources[$key] = [
            'repo'      => $repo,
            'ref'       => $ref,
            'sha'       => $head['sha'],
            'installed' => $now,
            'latest'    => $head['sha'],
            'checked'   => $now,
        ];
        self::saveSources($sources);
        return $result;
    }

    /** Ask GitHub for the newest commit of every source. @return string[] errors */
    public static function checkAll(): array
    {
        $errors  = [];
        $sources = self::getSources();
        foreach ($sources as $key => $src) {
            $head = self::resolve($src['repo'], $src['ref']);
            if (isset($head['error'])) {
                $errors[] = $key . ': ' . $head['error'];
                continue;
            }
            $sources[$key]['latest']  = $head['sha'];
            $sources[$key]['checked'] = date('Y-m-d H:i');
        }
        self::saveSources($sources);
        return $errors;
    }

    /* ------------------------------------------------- finish an update */

    /**
     * Run GLPI's "Update" + "Enable" for plugins that were active before their
     * files were replaced. Must run in a NEW request: then GLPI has not loaded
     * the old plugin code, so the new migration code is the one that runs.
     *
     * @param string[] $keys
     * @return array{done: string[], failed: string[]}
     */
    public static function finishUpdates(array $keys): array
    {
        $done = $failed = [];
        foreach ($keys as $key) {
            $plugin = new Plugin();
            if (!$plugin->getFromDBbyDir($key)) {
                $failed[] = $key;
                continue;
            }
            try {
                $id = (int) $plugin->getID();
                if ((int) $plugin->fields['state'] === Plugin::NOTUPDATED) {
                    $plugin->install($id);
                    $plugin->getFromDB($id);
                }
                if ((int) $plugin->fields['state'] === Plugin::NOTACTIVATED) {
                    $plugin->activate($id);
                    $plugin->getFromDB($id);
                }
                if ((int) $plugin->fields['state'] === Plugin::ACTIVATED) {
                    $done[] = $key;
                } else {
                    $failed[] = $key;
                }
            } catch (\Throwable $e) {
                $failed[] = $key;
            }
        }
        return ['done' => $done, 'failed' => $failed];
    }
}
