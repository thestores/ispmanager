<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\I18n\Lang;

/**
 * The websites of ONE customer. An ISPmanager website has one name, any number of aliases and ONE certificate, so
 * the website is what a certificate is installed on; an alias (also www) is a name that belongs to it. Aliases other
 * than www are offered as extra names of a multi-name order.
 */
final class Domains implements \SslPlugin\Panel\Domains
{
    /** aliases are read with one question per website: beyond this many websites only when a name needs them */
    private const EAGER = 100;

    /** @var array<int,array{name:string,type:string,root:string,site:string,cert:bool}>|null */
    private ?array $cache = null;
    /** @var array<string,string[]> website => its aliases */
    private array $aliases = [];

    public function __construct(private readonly Calls $panel, private readonly string $home)
    {
    }

    /** @return array<int,array{name:string,type:string,root:string,site:string,cert:bool}> */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $rows = [];
        foreach ($this->panel->call('sites') as $row) {
            $site   = is_array($row) ? (string)($row['name'] ?? '') : '';
            $name   = self::ascii($site);
            $folder = trim(str_replace('\\', '/', (string)($row['docroot'] ?? '')), '/');
            if (!self::validName($name) || isset($rows[$name])) {
                continue;
            }
            $usable      = $folder !== '' && preg_match('#(^|/)\.\.?(/|$)|[\x00-\x1f]#', $folder) !== 1;
            $rows[$name] = ['name' => $name, 'type' => 'site', 'root' => $usable ? rtrim($this->home, '/') . '/' . $folder : '', 'site' => $site, 'cert' => ($row['secure'] ?? '') === 'on'];
        }
        ksort($rows);

        return $this->cache = array_values($rows);
    }

    /** @return string[] */
    public function names(): array
    {
        return array_column($this->all(), 'name');
    }

    /** @return array{name:string,type:string,root:string,site:string,cert:bool}|null */
    public function owner(string $certificateName): ?array
    {
        $name = self::plain($certificateName);
        $base = str_starts_with($name, '*.') ? substr($name, 2) : $name;
        if (!self::validName($base)) {
            return null;
        }
        $rows = array_column($this->all(), null, 'name');
        if (isset($rows[$base])) {
            return $rows[$base];
        }
        if (!str_starts_with($name, '*.') && str_starts_with($name, 'www.') && isset($rows[substr($name, 4)])) {
            return $rows[substr($name, 4)];
        }
        foreach ($rows as $site => $row) {
            if (in_array($base, $this->aliasesOf((string)$site), true)) {
                return $row;
            }
        }

        return null;
    }

    /** The website of this very name, null when there is none. @return array{name:string,type:string,root:string,site:string,cert:bool}|null */
    public function site(string $name): ?array
    {
        return array_column($this->all(), null, 'name')[self::plain($name)] ?? null;
    }

    /** Aliases that can be added to a multi-name order of their website. @return string[] */
    public function extraNames(): array
    {
        $sites = $this->names();
        if (count($sites) > self::EAGER) {
            return [];
        }
        $out = [];
        foreach ($sites as $site) {
            foreach ($this->aliasesOf($site) as $alias) {
                if ($alias !== 'www.' . $site && !in_array($alias, $sites, true)) {
                    $out[] = $alias;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** An ISPmanager account has no e-mail address of its own; customers enter one for alerts on the plugin's page. */
    public function contactEmail(): string
    {
        return '';
    }

    /** @return string[] */
    private function aliasesOf(string $site): array
    {
        if (!isset($this->aliases[$site])) {
            $row  = $this->site($site);
            $text = '';
            if ($row !== null) {
                try {
                    $text = (string)($this->panel->call('site', ['elid' => $row['site']])['aliases'] ?? '');
                } catch (ApiException) {
                    $text = '';
                }
            }
            $names                = array_map(self::ascii(...), preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $this->aliases[$site] = array_values(array_unique(array_filter($names, self::validName(...))));
        }

        return $this->aliases[$site];
    }

    /** The panel shows an international name in its own letters; certificates and DNS use the xn-- form. */
    private static function ascii(string $name): string
    {
        $name = self::plain($name);
        if (preg_match('/[^\x20-\x7e]/', $name) === 1 && function_exists('idn_to_ascii')) {
            $name = (string)@idn_to_ascii($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }

        return $name;
    }

    public static function validName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D', $name) === 1;
    }

    private static function plain(string $name): string
    {
        return rtrim(mb_strtolower(trim($name)), '.');
    }
}
