<?php declare(strict_types=1);

namespace Rikudou\DynamoDbCache\Encoder;

use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Input\BatchGetItemInput;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use AsyncAws\DynamoDb\ValueObject\KeysAndAttributes;
use Rikudou\DynamoDbCache\Converter\PartitionItemConverter;
use Rikudou\DynamoDbCache\DynamoPartitionItem;
use Rikudou\DynamoDbCache\Encoder\CacheItemEncoderInterface;
use Rikudou\DynamoDbCache\Exception\CacheItemNotFoundException;

final readonly class PartitionItemEncoder implements CacheItemEncoderInterface {


    public function __construct(
        private CacheItemEncoderInterface $encoder,
        private DynamoDbClient $client,
        private string $tableName,
        private string $primaryField,
        private string $valueField,
        private bool $valueFieldBinary,
    ) {
    }

    /**
     * @see PartitionItemConverter
     */
    public function encode(mixed $input): string
    {
        return $this->encoder->encode($input);
    }

    public function decode(string $input): mixed
    {
        $value = $this->encoder->decode($input);

        if (! $value instanceof DynamoPartitionItem) {
            return $value;
        }

        $batchGetItemOutput = $this->client->batchGetItem(new BatchGetItemInput([
            'RequestItems' => [
                $this->tableName => new KeysAndAttributes([
                    'Keys' => array_map(function ($key) use ($value) {
                        return [
                            $this->primaryField => new AttributeValue([
                                'S' => DynamoPartitionItem::formatKey($value->prefix, $key),
                            ]),
                        ];
                    }, $value->keys),
                ]),
            ],
        ]));

        if ($batchGetItemOutput->getUnprocessedKeys() !== []) {
            return throw new CacheItemNotFoundException('Unprocessed keys for partition item');
        }

        $partitionedItems = $batchGetItemOutput->getResponses()[$this->tableName] ?? [];

        if (count($partitionedItems) !== count($value->keys)) {
            return throw new CacheItemNotFoundException('Not all keys were found for partition item');
        }

        usort(
            $partitionedItems,
            fn (array $a, array $b) => $a[$this->primaryField]->getS() <=> $b[$this->primaryField]->getS(),
        );

        $originalValue = '';

        foreach ($partitionedItems as $partitionedItem) {
            $partitionedItemValueField = $partitionedItem[$this->valueField] ?? null;
            $partitionedItemValue = $this->valueFieldBinary ? $partitionedItemValueField?->getB() : $partitionedItemValueField?->getS();

            if ($partitionedItemValue === null) {
                return throw new CacheItemNotFoundException('Original value not found for partition item');
            }

            $originalValue .= $partitionedItemValue;
        }

        return $this->encoder->decode($originalValue);
    }
}
