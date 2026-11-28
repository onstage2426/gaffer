<?php

declare(strict_types=1);

namespace Gaffer\Ai;

use Gaffer\Mcp\Mcp;

/**
 * Gaffer's server entry in an agent's project MCP config (JSON: {"<key>": {"gaffer": {...}}}).
 * Every other server and setting in the file is kept.
 */
final class McpConfig
{
    private const string SERVER = Mcp::SERVER;

    /**
     * @param array{command: string, args: list<string>} $launch
     * @return bool false when the file isn't valid JSON (left alone)
     */
    public static function write(string $file, string $key, array $launch): bool
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }

        $config = self::read_json($file);
        if ($config === null) {
            return false;
        }
        $servers = $config->{$key} ?? null;
        if (!$servers instanceof \stdClass) {
            $servers = new \stdClass();
        }
        $servers->{self::SERVER} = (object) ['type' => 'stdio', ...$launch];
        $config->{$key} = $servers;
        file_put_contents($file, self::encode($config));

        return true;
    }

    /**
     * Removes Gaffer's entry; deletes the file when nothing else is left.
     *
     * @return 'removed'|'updated'|null removed the file, kept the rest, or there was no entry
     */
    public static function remove(string $file, string $key): ?string
    {
        if (!is_file($file)) {
            return null;
        }

        $config = self::read_json($file);
        $servers = $config === null ? null : ($config->{$key} ?? null);
        if (!$servers instanceof \stdClass || !property_exists($servers, self::SERVER)) {
            return null;
        }
        unset($servers->{self::SERVER});
        if (get_object_vars($servers) === []) {
            unset($config->{$key});
        }

        return self::store($file, get_object_vars($config) === [] ? null : self::encode($config));
    }

    /** @return 'removed'|'updated' */
    private static function store(string $file, ?string $content): string
    {
        if ($content === null) {
            unlink($file);
            // An agent directory we created goes when it's empty.
            $dir = dirname($file);
            if ((scandir($dir) ?: []) === ['.', '..']) {
                rmdir($dir);
            }
            return 'removed';
        }
        file_put_contents($file, $content);

        return 'updated';
    }

    /**
     * The file's config as objects (so `{}` stays `{}`): empty when there's no file, null when
     * it isn't a JSON object.
     */
    private static function read_json(string $file): ?\stdClass
    {
        if (!is_file($file)) {
            return new \stdClass();
        }
        $config = json_decode((string) file_get_contents($file));

        return $config instanceof \stdClass ? $config : null;
    }

    private static function encode(\stdClass $config): string
    {
        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
