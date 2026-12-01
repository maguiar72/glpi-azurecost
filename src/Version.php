<?php

namespace GlpiPlugin\Azurecost;

/**
 * "Plugin version" box of the settings: the installed version against the latest release on GitHub.
 * The only outgoing call that is not set up by an administrator; it can be turned off ("version_check").
 * Nothing is sent but the request itself. Cached for 12 hours; after a failure, no new try for an hour
 * and the last good answer is kept for 7 days.
 */
final class Version
{
    public const API = 'https://api.github.com/repos/maguiar72/glpi-azurecost/releases/latest';
    public const CACHE = 'azurecost_latest_release';
    public const RETRY = 'azurecost_latest_release_retry';

    /**
     * @param callable|null $transport same signature as Http::request(), for the tests
     * @return array{installed:string,state:string,latest:?string,url:?string,reason:?string,checked:?string}
     */
    public static function status(?callable $transport = null): array
    {
        global $GLPI_CACHE;

        $out = ['installed' => PLUGIN_AZURECOST_VERSION, 'state' => 'unknown', 'latest' => null, 'url' => null, 'reason' => null, 'checked' => null];
        if (!Config::int('version_check')) {
            return ['reason' => 'disabled'] + $out;
        }
        $known = $GLPI_CACHE->get(self::CACHE);
        $fresh = is_array($known) && ($known['time'] ?? 0) > time() - 12 * 3600;
        if (!$fresh && !$GLPI_CACHE->get(self::RETRY)) {
            try {
                $r = ($transport ?? [Http::class, 'request'])('GET', self::API, ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'glpi-azurecost'], null, 3, 3);
                $tag = (string) (json_decode($r['body'], true)['tag_name'] ?? '');
                $url = (string) (json_decode($r['body'], true)['html_url'] ?? '');
                if ($r['status'] === 200 && preg_match('/^v?\d+\.\d+\.\d+$/', $tag)) {
                    // only a link to GitHub is ever shown
                    $known = ['tag' => ltrim($tag, 'v'), 'url' => str_starts_with($url, 'https://github.com/') ? $url : null, 'time' => time()];
                    $GLPI_CACHE->set(self::CACHE, $known, 7 * 86400);
                    $fresh = true;
                } else {
                    $out['reason'] = in_array($r['status'], [403, 429], true) ? 'limit' : ($r['status'] === 404 ? 'none' : 'unreadable');
                }
            } catch (\Throwable) {
                $out['reason'] = 'unreachable';
            }
            if (!$fresh) {
                $GLPI_CACHE->set(self::RETRY, 1, 3600);
            }
        }
        if (is_array($known)) {
            $out['latest'] = $known['tag'];
            $out['url'] = $known['url'];
            $out['checked'] = date('Y-m-d H:i', (int) $known['time']);
            $out['state'] = version_compare(PLUGIN_AZURECOST_VERSION, $known['tag'], '<') ? 'update' : 'current';
            $out['reason'] = null;
        } else {
            $out['reason'] ??= 'unreachable';
        }
        return $out;
    }

    public static function forget(): void
    {
        global $GLPI_CACHE;
        $GLPI_CACHE->delete(self::CACHE);
        $GLPI_CACHE->delete(self::RETRY);
    }
}
