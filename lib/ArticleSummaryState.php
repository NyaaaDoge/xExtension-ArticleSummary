<?php

/** Small, bounded runtime state. No database transaction is held while calling a model. */
final class ArticleSummaryState
{
  public const DAILY_LIMIT = 100;
  /** @var array<int, array{path: string, guard: string}> */
  private static array $articleLocks = [];

  public static function dailyLimit(mixed $value): int
  {
    $limit = filter_var($value, FILTER_VALIDATE_INT);
    return is_int($limit) && $limit > 0 ? $limit : self::DAILY_LIMIT;
  }

  public static function feedSettings(?FreshRSS_Feed $feed): array
  {
    $settings = $feed?->attributeArray(ArticleSummaryStore::AUTOMATION) ?? [];
    $minimum = filter_var($settings['min_characters'] ?? 0, FILTER_VALIDATE_INT);
    return [
      'enabled' => ($settings['enabled'] ?? false) === true,
      'min_characters' => is_int($minimum) && $minimum >= 0 ? $minimum : 0,
    ];
  }

  public static function userPath(string $suffix): string
  {
    $user = Minz_User::name();
    if ($user === null || $user === '' || !defined('USERS_PATH')) {
      throw new RuntimeException(_t('ArticleSummary.status.storage_failed'));
    }
    return USERS_PATH . '/' . $user . '/.articlesummary-' . $suffix;
  }

  /** Exact article locks exist only while requests run; a short guard makes unlink/reopen safe. */
  public static function lockArticle(string $id): mixed
  {
    $guardPath = self::userPath('requests.lock');
    $guard = self::lockFile($guardPath, true);
    try {
      // A killed PHP process releases its OS lock. Remove its leftover file on the next request.
      foreach (glob(self::userPath('request-*.lock')) ?: [] as $orphan) {
        $probe = @fopen($orphan, 'c+');
        if ($probe === false) continue;
        $unused = flock($probe, LOCK_EX | LOCK_NB);
        fclose($probe);
        if ($unused) @unlink($orphan);
      }
      $path = self::userPath('request-' . hash('sha256', $id) . '.lock');
      $handle = self::lockFile($path, false);
      self::$articleLocks[get_resource_id($handle)] = ['path' => $path, 'guard' => $guardPath];
      return $handle;
    } finally {
      self::release($guard);
    }
  }

  /** @return resource */
  public static function lockFile(string $path, bool $wait): mixed
  {
    $handle = @fopen($path, 'c+');
    if ($handle === false) throw new RuntimeException(_t('ArticleSummary.status.storage_failed'));
    if (!flock($handle, LOCK_EX | ($wait ? 0 : LOCK_NB))) {
      fclose($handle);
      throw new RuntimeException(_t('ArticleSummary.status.busy'), 409);
    }
    return $handle;
  }

  public static function release(mixed $handle): void
  {
    if (is_resource($handle)) {
      $id = get_resource_id($handle);
      $article = self::$articleLocks[$id] ?? null;
      $guard = null;
      try {
        if ($article !== null) $guard = self::lockFile($article['guard'], true);
      } catch (RuntimeException $error) {
        // Still release the OS lock if cleanup fails; a later request can remove the file.
      } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
        if ($article !== null) {
          if (is_resource($guard)) @unlink($article['path']);
          unset(self::$articleLocks[$id]);
        }
        if (is_resource($guard)) self::release($guard);
      }
    }
  }

  public static function day(?string $timezone, ?DateTimeImmutable $now = null): string
  {
    try {
      $zone = new DateTimeZone($timezone ?: date_default_timezone_get());
    } catch (Exception $error) {
      $zone = new DateTimeZone(date_default_timezone_get());
    }
    return ($now ?? new DateTimeImmutable())->setTimezone($zone)->format('Y-m-d');
  }

  /** Reserve immediately before the upstream call; failed upstream calls also consume a slot. */
  public static function reserveAutomaticCall(string $path, int $limit, string $day): void
  {
    $handle = self::lockFile($path, true);
    try {
      $raw = stream_get_contents($handle, 1024);
      $state = $raw === '' ? [] : json_decode((string) $raw, true);
      if (!is_array($state)) throw new RuntimeException(_t('ArticleSummary.status.storage_failed'));
      $count = ($state['day'] ?? '') === $day ? ($state['count'] ?? null) : 0;
      if (!is_int($count) || $count < 0) throw new RuntimeException(_t('ArticleSummary.status.storage_failed'));
      if ($count >= $limit) throw new RuntimeException(_t('ArticleSummary.status.daily_limit'), 429);
      $json = json_encode(['day' => $day, 'count' => $count + 1], JSON_THROW_ON_ERROR);
      rewind($handle);
      if (fwrite($handle, $json) !== strlen($json) || !ftruncate($handle, strlen($json)) || !fflush($handle)) {
        throw new RuntimeException(_t('ArticleSummary.status.storage_failed'));
      }
    } finally {
      self::release($handle);
    }
  }
}
