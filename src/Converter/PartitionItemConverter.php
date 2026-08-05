<?php

namespace Rikudou\DynamoDbCache\Converter;

use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Input\BatchWriteItemInput;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use AsyncAws\DynamoDb\ValueObject\PutRequest;
use AsyncAws\DynamoDb\ValueObject\WriteRequest;
use Psr\Cache\CacheItemInterface;
use Ramsey\Uuid\Uuid;
use Rikudou\DynamoDbCache\Converter\CacheItemConverterInterface;
use Rikudou\DynamoDbCache\DynamoCacheItem;
use Rikudou\DynamoDbCache\DynamoPartitionItem;

final class PartitionItemConverter implements CacheItemConverterInterface
{
    private const MAX_ITEM_SIZE_IN_BYTES = 400 * 1_024; // 400 KB

    public function __construct(
        private CacheItemConverterInterface $converter,
        private DynamoDbClient $client,
        private string $tableName,
        private string $primaryField,
        private string $ttlField,
        private string $valueField,
        private bool $valueFieldBinary,
    ) {
    }

    public function supports(CacheItemInterface $cacheItem): bool
    {
        return true;
    }

    public function convert(CacheItemInterface $cacheItem): DynamoCacheItem
    {
        $cacheItem = $this->converter->convert($cacheItem);
        $cacheItemSize = $this->calculateItemSizeInBytes($cacheItem);

        if ($cacheItemSize <= self::MAX_ITEM_SIZE_IN_BYTES) {
            return $cacheItem; // partitioning not needed
        }

        $maxValueSize = self::MAX_ITEM_SIZE_IN_BYTES
            - ($cacheItemSize - strlen($cacheItem->getRaw())) // cache item size without value
            - strlen(DynamoPartitionItem::formatKey('', method_exists(Uuid::class, 'uuid7') ? '00000000-0000-0000-0000-000000000000' : '00')) // partition key without prefix
        ;

        if ($maxValueSize <= 0) {
            return $cacheItem; // not enough bytes left for partitioning
        }

        $partitionValues = str_split($cacheItem->getRaw(), $maxValueSize);
        $partitionKeys = array_map(
            fn (int $partitionKey) => method_exists(Uuid::class, 'uuid7') ? (string) Uuid::uuid7() : sprintf('%02d', $partitionKey),
            array_keys($partitionValues),
        );

        $cacheItemExpiresAt = $cacheItem->getExpiresAt()?->getTimestamp();
        $batchWriteItemOutput = $this->client->batchWriteItem(new BatchWriteItemInput([
            'RequestItems' => [
                $this->tableName => array_map(
                    fn (string $partitionValue, string $partitionKey) => new WriteRequest([
                        'PutRequest' => new PutRequest([
                            'Item' => [
                                $this->primaryField => new AttributeValue([
                                    'S' => DynamoPartitionItem::formatKey($cacheItem->getKey(), $partitionKey),
                                ]),
                                $this->valueField => new AttributeValue([
                                    $this->valueFieldBinary ? 'B' : 'S' => $partitionValue,
                                ]),
                            ] + ($cacheItemExpiresAt !== null ? [
                                $this->ttlField => new AttributeValue([
                                    'N' => (string) $cacheItemExpiresAt,
                                ]),
                            ] : []),
                        ]),
                    ]),
                    $partitionValues,
                    $partitionKeys,
                ),
            ],
        ]));

        if ($batchWriteItemOutput->getUnprocessedItems() !== []) {
            return $cacheItem;
        }

        return $cacheItem->set(new DynamoPartitionItem($cacheItem->getKey(), $partitionKeys));
    }

    /**
     * @see https://docs.aws.amazon.com/amazondynamodb/latest/developerguide/CapacityUnitCalculations.html
     * @see https://github.com/zaccharles/dynamodb-calculator
     */
    private function calculateItemSizeInBytes(DynamoCacheItem $cacheItem): int
    {
        $size = strlen($this->primaryField) + strlen($cacheItem->getKey());
        $size += strlen($this->valueField) + strlen($cacheItem->getRaw());
        $expiresAt = $cacheItem->getExpiresAt();

        if ($expiresAt !== null) {
            // The size of a number is approximately (number of UTF-8-encoded bytes of attribute name) + (1 byte per two significant digits) + (1 byte).
            $size += strlen($this->ttlField) + (int) ceil(strlen((string) $expiresAt->getTimestamp()) / 2) + 1;
        }

        return $size;
    }
}
