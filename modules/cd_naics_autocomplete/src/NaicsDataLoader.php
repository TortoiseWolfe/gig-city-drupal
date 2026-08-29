<?php

declare(strict_types=1);

namespace Drupal\cd_naics_autocomplete;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleExtensionList;

/**
 * Loads + searches the bundled 2017 NAICS reference data.
 *
 * The data ships inside the module (data/naics-2017.json) rather than the
 * repo-root data/ dir, because data/ is NOT mounted into the container — the
 * module directory IS (bind mount locally, named volume on Swarm), so bundling
 * keeps the endpoint working everywhere the module is enabled. Source: U.S.
 * Census Bureau 2017 NAICS Descriptions (public domain). Shape per entry:
 * {code, title, description}, ~2,196 entries. See data/naics/README.md.
 */
class NaicsDataLoader {

  private const CACHE_ID = 'cd_naics_autocomplete:dataset';

  /**
   * In-request memo so repeated matches() calls don't re-decode the JSON.
   *
   * @var array<int, array{code: string, title: string, description: string}>|null
   */
  private ?array $dataset = NULL;

  public function __construct(
    private readonly ModuleExtensionList $moduleList,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Return the full NAICS dataset (decoded once, then cached).
   *
   * @return array<int, array{code: string, title: string, description: string}>
   */
  public function all(): array {
    if ($this->dataset !== NULL) {
      return $this->dataset;
    }
    $cached = $this->cache->get(self::CACHE_ID);
    if ($cached && is_array($cached->data)) {
      return $this->dataset = $cached->data;
    }

    $path = $this->moduleList->getPath('cd_naics_autocomplete') . '/data/naics-2017.json';
    $raw = is_readable($path) ? file_get_contents($path) : FALSE;
    $decoded = $raw === FALSE ? NULL : json_decode($raw, TRUE);
    $this->dataset = is_array($decoded) ? $decoded : [];

    // Permanent cache — the dataset is static reference data; it only changes
    // when the bundled file changes (which is a code deploy + cache rebuild).
    $this->cache->set(self::CACHE_ID, $this->dataset, CacheBackendInterface::CACHE_PERMANENT);
    return $this->dataset;
  }

  /**
   * Find NAICS entries matching a query, by code prefix OR title substring.
   *
   * @param string $query
   *   The user's typed string.
   * @param int $limit
   *   Max results to return.
   *
   * @return array<int, array{code: string, title: string, description: string}>
   *   Matching entries, code-prefix matches ranked before title matches.
   */
  public function match(string $query, int $limit = 10): array {
    $query = trim($query);
    if ($query === '') {
      return [];
    }
    $needle = mb_strtolower($query);
    $code_matches = [];
    $title_matches = [];

    foreach ($this->all() as $entry) {
      if (!isset($entry['code'], $entry['title'])) {
        continue;
      }
      // Code-prefix match (the most common intent — "541…").
      if (str_starts_with((string) $entry['code'], $query)) {
        $code_matches[] = $entry;
      }
      // Title substring match (case-insensitive) — but don't double-list.
      elseif (str_contains(mb_strtolower((string) $entry['title']), $needle)) {
        $title_matches[] = $entry;
      }
      if (count($code_matches) >= $limit) {
        break;
      }
    }

    // Code matches first (shorter codes = broader sectors, naturally ordered by
    // the source file), then title matches, capped at $limit overall.
    return array_slice(array_merge($code_matches, $title_matches), 0, $limit);
  }

}
