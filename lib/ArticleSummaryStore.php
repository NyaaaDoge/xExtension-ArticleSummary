<?php

/** Store only our namespaced attribute, using FreshRSS's current user/database connection. */
final class ArticleSummaryStore extends Minz_ModelPdo
{
  public const SUMMARY = 'articlesummary_summary';
  public const AUTOMATION = 'articlesummary_automation';
  private const WRITE_MARKER = 'articlesummary_write';
  private bool $sqliteProtectionReady = false;

  public function saveSummary(string $id, string $markdown): bool
  {
    return $this->mergeAttribute('_entry', $id, self::SUMMARY, $markdown);
  }

  public function saveFeedSettings(int $id, array $settings): bool
  {
    return $this->mergeAttribute('_feed', (string) $id, self::AUTOMATION, $settings);
  }

  /** Compare-and-swap prevents a concurrent attribute change from being silently lost. */
  private function mergeAttribute(string $table, string $id, string $key, mixed $value): bool
  {
    $sqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    if ($sqlite) $this->protectSqliteAttributes();
    for ($attempt = 0; $attempt < 5; $attempt++) {
      $select = $this->pdo->prepare('SELECT attributes FROM `' . $table . '` WHERE id = ?');
      if ($select === false || !$select->execute([$id])) return false;
      $row = $select->fetch(PDO::FETCH_ASSOC);
      // End the read before writing: concurrent SQLite readers cannot both upgrade their locks.
      $select->closeCursor();
      if (!is_array($row)) return false; // Deleted during generation: never recreate the entry.
      $original = $row['attributes'];
      $attributes = $original === null || $original === '' ? [] : json_decode($original, true);
      if (!is_array($attributes)) return false;
      if (($attributes[$key] ?? null) === $value) return true;
      $attributes[$key] = $value;
      // The trigger removes this marker in the same statement. It is never stored in a snapshot.
      if ($sqlite) $attributes[self::WRITE_MARKER] = $key;
      $json = json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $where = $original === null ? 'attributes IS NULL' : 'attributes = ?';
      $update = $this->pdo->prepare('UPDATE `' . $table . '` SET attributes = ? WHERE id = ? AND ' . $where);
      $params = [$json, $id];
      if ($original !== null) $params[] = $original;
      if ($update === false || !$update->execute($params)) return false;
      if ($update->rowCount() === 1) return true;
    }
    return false;
  }

  /** Native DAOs replace the whole attributes JSON, including snapshots read before our save. */
  private function protectSqliteAttributes(): void
  {
    if ($this->sqliteProtectionReady) return;
    foreach (['_entry' => self::SUMMARY, '_feed' => self::AUTOMATION] as $table => $key) {
      $trigger = '_articlesummary' . $table . '_attributes';
      $path = '$.' . $key;
      $marker = '$.' . self::WRITE_MARKER;
      $old = "(CASE WHEN json_valid(OLD.attributes) THEN OLD.attributes ELSE '{}' END)";
      // Native DAOs serialize an empty attribute array as [], which json_set cannot add keys to.
      $new = "(CASE WHEN json_valid(NEW.attributes) THEN
        CASE WHEN json_type(NEW.attributes) = 'object' THEN NEW.attributes ELSE '{}' END ELSE '{}' END)";
      $sql = "CREATE TRIGGER IF NOT EXISTS `{$trigger}` AFTER UPDATE OF attributes ON `{$table}`
        WHEN json_extract({$old}, '{$marker}') IS NOT '{$key}' AND (
          json_extract({$new}, '{$marker}') IS '{$key}' OR (
            json_type({$old}, '{$path}') IS NOT NULL AND
            json_extract({$new}, '{$path}') IS NOT json_extract({$old}, '{$path}')
          )
        )
        BEGIN
          UPDATE `{$table}` SET attributes = json_set(
            CASE WHEN json_extract({$new}, '{$marker}') IS '{$key}' THEN {$new}
              ELSE json_set({$new}, '{$path}', json_extract({$old}, '{$path}')) END,
            '{$marker}', '{$key}') WHERE id = NEW.id;
          UPDATE `{$table}` SET attributes = json_remove(attributes, '{$marker}') WHERE id = NEW.id;
        END";
      if ($this->pdo->exec($sql) === false) {
        throw new RuntimeException('Could not protect saved AI summary attributes.');
      }
    }
    $this->sqliteProtectionReady = true;
  }
}
