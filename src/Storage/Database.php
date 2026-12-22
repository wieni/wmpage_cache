<?php

namespace Drupal\wmpage_cache\Storage;

use Drupal\Core\Database\Connection;
use Drupal\wmpage_cache\Cache;
use Drupal\wmpage_cache\CacheSerializerInterface;
use Drupal\wmpage_cache\Exception\NoSuchCacheEntryException;

class Database implements StorageInterface
{
    public const TX = 'wmpage_cache_storage';
    public const TABLE_ENTRIES = 'wmpage_cache';
    public const TABLE_TAGS = 'wmpage_cache_tags';

    /** @var Connection */
    protected $db;
    /** @var CacheSerializerInterface */
    protected $serializer;
    /** @var array<string, true> */
    protected $existingTables = [];

    public function __construct(
        Connection $db,
        CacheSerializerInterface $serializer
    ) {
        $this->db = $db;
        $this->serializer = $serializer;
    }

    public function load(string $id, bool $includeBody = true): Cache
    {
        $item = $this->loadMultiple([$id], $includeBody)->current();
        if (!$item) {
            throw new NoSuchCacheEntryException($id);
        }

        return $item;
    }

    public function loadMultiple(array $ids, bool $includeBody = true): \Iterator
    {
        if (empty($ids)) {
            return;
        }

        $fields = ['id', 'uri', 'method', 'expiry'];
        if ($includeBody) {
            $fields[] = 'content';
            $fields[] = 'headers';
        }

        if (!$this->tableExists(self::TABLE_ENTRIES)) {
            throw new NoSuchCacheEntryException(
                reset($ids),
                'Cache entry table does not exist.'
            );
        }

        $stmt = $this->db->select(self::TABLE_ENTRIES, 'c')
            ->fields('c', $fields)
            ->condition('c.id', $ids, 'IN')
            ->condition('c.expiry', time(), '>=')
            ->execute();

        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            yield $this->assocRowToEntry($row);
        }
    }

    public function set(Cache $item, array $tags): void
    {
        $id = $item->getId();

        if (!$this->tableExists(self::TABLE_ENTRIES)) {
            return;
        }

        if (!$this->tableExists(self::TABLE_TAGS)) {
            return;
        }

        $tx = $this->db->startTransaction(self::TX);
        $tags = array_unique($tags);

        try {
            // Add cache entry
            $this->db->upsert(self::TABLE_ENTRIES)
                ->key($id)
                // TODO: add validation that the serializer made an associative
                // array with all the necessary fields.
                ->fields($this->serializer->normalize($item))
                ->execute();

            // Delete old tags
            $this->db->delete(self::TABLE_TAGS)
                ->condition('id', $id)
                ->execute();

            // Add new tags
            $insert = $this->db->insert(self::TABLE_TAGS)
                ->fields(['id', 'tag']);

            foreach ($tags as $tag) {
                $insert->values([$id, $tag]);
            }

            $insert->execute();
        } catch (\Exception $e) {
            $tx->rollback();
            // TODO add the fact that we rollbacked to the exception.
            throw $e;
        }

        unset($tx); // commit, btw this is marginaal AS FUCK.
    }

    public function getExpired(int $amount): array
    {
        if (!$this->tableExists(self::TABLE_ENTRIES)) {
            return [];
        }

        $q = $this->db->select(self::TABLE_ENTRIES, 'c')
            ->fields('c', ['id']);
        $q->condition('c.expiry', time(), '<');
        $q->range(0, $amount);

        return $q->execute()->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function getByTags(array $tags): array
    {
        if (!$tags) {
            return [];
        }

        if (!$this->tableExists(self::TABLE_ENTRIES)) {
            return [];
        }

        if (!$this->tableExists(self::TABLE_TAGS)) {
            return [];
        }

        $q = $this->db->select(self::TABLE_ENTRIES, 'c')
            ->fields('c', ['id']);
        $q->condition('c.expiry', time(), '>=');
        $q->innerJoin(self::TABLE_TAGS, 't', 't.id = c.id');
        $q->condition('t.tag', $tags, 'IN');
        return $q->execute()->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function remove(array $ids): void
    {
        if (empty($ids)) {
            return;
        }

        if (!$this->tableExists(self::TABLE_ENTRIES)) {
            return;
        }

        if (!$this->tableExists(self::TABLE_TAGS)) {
            return;
        }

        $tx = $this->db->startTransaction(self::TX);

        try {
            $this->db->delete(self::TABLE_ENTRIES)
                ->condition('id', $ids, 'IN')
                ->execute();

            $this->db->delete(self::TABLE_TAGS)
                ->condition('id', $ids, 'IN')
                ->execute();
        } catch (\Exception $e) {
            $tx->rollback();
            // TODO add the fact that we rollbacked to the exception.
            throw $e;
        }

        unset($tx); // commit, btw this is marginaal AS FUCK.
    }

    public function flush(): void
    {
        if (!$this->tableExists(self::TABLE_ENTRIES)) {
            return;
        }

        // Keep it transactional or risk a race with truncate?
        $ids = $this->db->select(self::TABLE_ENTRIES, 'c')
            ->fields('c', ['id'])
            ->execute()->fetchCol();

        while (!empty($ids)) {
            $this->remove(array_splice($ids, 0, 50));
        }
    }

    /**
     * Checks a table once per request, unless it doesn't exist yet.
     */
    protected function tableExists(string $table): bool
    {
        if (isset($this->existingTables[$table])) {
            return true;
        }

        if (!$this->db->schema()->tableExists($table)) {
            return false;
        }

        return $this->existingTables[$table] = true;
    }

    protected function assocRowToEntry(array $row): Cache
    {
        return $this->serializer->denormalize($row);
    }
}
