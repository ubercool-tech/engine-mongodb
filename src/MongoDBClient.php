<?php

namespace Engine\Database\MongoDB;

use Engine\Database\Contract\DataSourceInterface;
use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\Exception\DataNotFoundException;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\Exception;
use MongoDB\Driver\Exception\RuntimeException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use Throwable;

class MongoDBClient implements DataSourceInterface
{
    private Manager $mongo;

    /**
     * @throws CoreDatabaseException
     */
    public function __construct(
        string $host,
        int $port,
        private string  $dbName,
    )
    {
        try {
            $this->mongo = new Manager(
                "mongodb://"
                . $host . ":"
                . $port . '/' . $dbName
            );

        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'Error setting up MongoDB instance',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'message' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }
    }

    /**
     * @throws CoreDatabaseException
     * @throws Exception
     */
    public function select(
        string $dataStorageName,
        array $condition,
        ?array $fields = null,
        ?array $sort = null,
        ?int $limit = null,
        array|string|null $additionalParams = null,
    ): array
    {
        $collection = $dataStorageName;
        $search_array = $condition;
        $prj_array = $fields;
        $sort_array = $sort;
        try {
            $opts = [];
            if ($sort_array) {
                if (!is_array($sort_array)) {
                    $sort_array = [$sort_array];
                }
                $opts['sort'] = $sort_array;
            }
            if ($prj_array) {
                if (!is_array($prj_array)) {
                    $prj_array = [$prj_array];
                }
                $opts['projection'] = $prj_array;
            }
            if ($limit) {
                $opts['limit'] = $limit;
            }
            if (is_array($additionalParams) && isset($additionalParams['skip'])) {
                $opts['skip'] = (int) $additionalParams['skip'];
            }
            if ($query = new Query($search_array, $opts)) {
                if ($data = $this->mongo->executeQuery($this->dbName . '.' . $collection, $query)) {
                    $data->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);

                    return iterator_to_array($data);
                }
            }
        } catch (RuntimeException $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }

        return [];
    }

    /**
     * @throws CoreDatabaseException
     */
    public function upsert(
        $collection,
        $data,
        array $condition = [],
        bool $upsert = true,
        bool $multi = false,
        bool $ordered = true
    ): bool
    {
        try {
            $n_opts = array();
            if ($upsert) {
                $n_opts['upsert'] = true;
            }
            if ($multi) {
                $n_opts['multi'] = true;
            }
            $bulk = new BulkWrite(['ordered' => $ordered]);
            $bulk->update(
                $condition,
                $data,
                $n_opts
            );
            $result = $this->mongo->executeBulkWrite($this->dbName . '.' . $collection, $bulk);
            return ($result->getMatchedCount() > 0
                    and $result->getModifiedCount() > 0)
                or ($result->getMatchedCount() == 0
                    and $result->getUpsertedCount() > 0);
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function insert(
        string $dataStorageName,
        array $values,
        array|string|null $additionalParams = null,
    ): int|string
    {
        try {
            $bulk = new BulkWrite(['ordered' => true]);
            $id = $bulk->insert($values);
            $result = $this->mongo->executeBulkWrite($this->dbName . '.' . $dataStorageName, $bulk);
            if ($result->getInsertedCount() > 0) {
                return (string)$id;
            }
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }

        return 0;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function delete(
        string $dataStorageName,
        array $condition,
    ): bool
    {
        try {
            $bulk = new BulkWrite(['ordered' => false]);
            $bulk->delete($condition);
            $result = $this->mongo->executeBulkWrite($this->dbName . '.' . $dataStorageName, $bulk);
            if ($result->getDeletedCount() > 0) {
                return true;
            }
        } catch (RuntimeException $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }

        return false;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function distinct($collection, $filed, array $query = []): mixed
    {
        try {
            if (!empty($query)) {
                $command = new Command(["distinct" => $collection, "key" => $filed, "query" => $query]);
            } else {
                $command = new Command(["distinct" => $collection, "key" => $filed]);
            }

            if ($data = $this->mongo->executeCommand($this->dbName, $command)) {
                $data->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
                $parsed_data = iterator_to_array($data);
                if (!empty($parsed_data[0]['values'])) {
                    return $parsed_data[0]['values'];
                }
            }
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }

        return false;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function createIndex(
        string $dataStorageName,
        array $keys,
        array $options = [],
    ): void
    {
        try {
            $this->mongo->executeCommand(
                $this->dbName,
                new Command([
                    'createIndexes' => $dataStorageName,
                    'indexes' => [
                        [
                            'key' => $keys,
                            'name' => $options['name'] ?? implode('_', array_keys($keys)),
                        ] + $options,
                    ],
                ]),
            );
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ],
            );
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function isDataStorageExists(string $dataStorageName): bool
    {
        try {
            $data = $this->mongo->executeCommand(
                $this->dbName,
                new Command(
                    [
                        'listCollections' => 1,
                        'filter' => [
                            'name' => $dataStorageName,
                        ],
                    ],
                ),
            );
            $data->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);

            return iterator_to_array($data) !== [];
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ],
            );
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function createDataStorage(string $dataStorageName): void
    {
        try {
            $this->mongo->executeCommand(
                $this->dbName,
                new Command(
                    [
                        'create' => $dataStorageName,
                    ],
                ),
            );
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ],
            );
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function count(
        string $dataStorageName,
        array $condition,
        array|string|null $additionalParams = null
    ): int
    {
        if (!empty($condition)) {
            $command = new Command(["count" => $dataStorageName, "query" => $condition]);
        } else {
            $command = new Command(["count" => $dataStorageName]);
        }
        try {
            $data = $this->mongo->executeCommand($this->dbName, $command);
            $data->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
            $count = iterator_to_array($data);
            if ($count[0]['ok'] == 1) {
                return $count[0]['n'];
            }
        } catch (Throwable $e) {
            throw new CoreDatabaseException(
                message: 'MongoDB error',
                sourceClass: self::class,
                previous: $e,
                context: [
                    'method' => __METHOD__,
                    'error' => $e->getMessage(),
                    'params' => get_defined_vars(),
                ]
            );
        }

        return 0;
    }

    /**
     * @throws Exception
     */
    public function aggregate(
        string $collection,
        array $query,
        int $limit = 1000,
        bool $allowDiskUse = false,
    ): array
    {
        $command = new Command([
            'aggregate' => $collection,
            'pipeline' => $query,
            'cursor' => [
                'batchSize' => $limit,
            ],
            'allowDiskUse' => $allowDiskUse,
        ]);
        $data = $this->mongo->executeCommand($this->dbName, $command);
        $data->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);

        return iterator_to_array($data);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function update(
        string $dataStorageName,
        array $values,
        ?array $condition,
        array|string|null $additionalParams = null,
        ?bool $trackChange = true
    ): bool
    {
        return $this->upsert(
            $dataStorageName,
            $values,
            $condition,
            $additionalParams['upsert'] ?? false,
            $additionalParams['multi'] ?? false,
            $additionalParams['ordered'] ?? false,
        );
    }

    /**
     * @throws DataNotFoundException|CoreDatabaseException
     */
    public function exists(
        string $dataStorageName,
        array $condition,
        array|string|null $additionalParams = null
    ): bool
    {
        return $this->count(
                $dataStorageName,
                $condition,
            ) > 0;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function beginTransaction(): void
    {
        throw new CoreDatabaseException('Transactions are not supported');
    }

    /**
     * @throws CoreDatabaseException
     */
    public function commitTransaction(): void
    {
        throw new CoreDatabaseException('Transactions are not supported');
    }

    /**
     * @throws CoreDatabaseException
     */
    public function rollbackTransaction(): void
    {
        throw new CoreDatabaseException('Transactions are not supported');
    }
}
