<?php declare(strict_types=1);

namespace Rikudou\DynamoDbCache;

final class DynamoPartitionItem
{
    /**
     * @param array<string> $keys
     */
    public function __construct(
        public string $prefix,
        public array $keys,
    ) {
    }

    public static function formatKey(string $prefix, string $key): string
    {
        return sprintf('%s:%s', $prefix, $key);
    }
}
