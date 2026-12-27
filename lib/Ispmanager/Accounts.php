<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/** Root side: which customers an administrator or a reseller may see. The panel's own list decides, never the request. */
final class Accounts
{
    /**
     * The scheduler's overview (Plugin::INDEX), cut down to one reseller's customers.
     *
     * @param array<string,array{owner:string,active:bool}>|null $users tests; null = ask the panel
     * @return array{written_at:int,accounts:object}
     */
    public static function overview(string $reseller, ?array $users = null, string $index = Plugin::INDEX): array
    {
        $known = (new JsonFile($index))->read();
        $rows  = is_array($known['accounts'] ?? null) ? $known['accounts'] : [];
        if ($reseller !== '') {
            $users ??= Mgr::users() ?? [];
            $rows    = array_filter($rows, static fn (string|int $user): bool => ($users[(string)$user]['owner'] ?? '') === $reseller, ARRAY_FILTER_USE_KEY);
        }

        return ['written_at' => (int)($known['written_at'] ?? 0), 'accounts' => (object)$rows];
    }
}
