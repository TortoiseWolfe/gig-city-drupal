<?php

declare(strict_types=1);

namespace Drupal\cd_unspsc_autocomplete;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleExtensionList;

/**
 * Loads + searches the bundled UNSPSC reference data.
 *
 * The data ships inside the module (data/unspsc-v10.json) — same rationale as
 * cd_naics_autocomplete: the repo-root data/ dir isn't mounted into the
 * container, the module dir is. ~23,873 distinct codes across the four UNSPSC
 * levels (Segment/Family/Class/Commodity), shape {code, title, description}
 * where description is the level name. Source: the UNSPSC v10 (2007) codeset
 * published by Public Works & Government Services Canada under the Open
 * Government Licence – Canada (redistributable). See data/README.md.
 *
 * v10 is an older codeset (current UNSPSC is ~v26), but it's the cleanly
 * redistributable one, and the top-level Segment/Family/Class codes — the
 * useful granularity for a strategy-form "Product Type" hint — are stable.
 */
class UnspscDataLoader {

  private const CACHE_ID = 'cd_unspsc_autocomplete:dataset';

  /**
   * In-request memo so repeated match() calls don't re-decode the JSON.
   *
   * @var array<int, array{code: string, title: string, description: string}>|null
   */
  private ?array $dataset = NULL;

  public function __construct(
    private readonly ModuleExtensionList $moduleList,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Return the full UNSPSC dataset (decoded once, then cached).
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

    $path = $this->moduleList->getPath('cd_unspsc_autocomplete') . '/data/unspsc-v10.json';
    $raw = is_readable($path) ? file_get_contents($path) : FALSE;
    $decoded = $raw === FALSE ? NULL : json_decode($raw, TRUE);
    $this->dataset = is_array($decoded) ? $decoded : [];

    // Permanent cache — static reference data; only changes on a code deploy.
    $this->cache->set(self::CACHE_ID, $this->dataset, CacheBackendInterface::CACHE_PERMANENT);
    return $this->dataset;
  }

  /**
   * Find UNSPSC entries matching a query, by code prefix OR title substring.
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
      if (str_starts_with((string) $entry['code'], $query)) {
        $code_matches[] = $entry;
      }
      elseif (str_contains(mb_strtolower((string) $entry['title']), $needle)) {
        $title_matches[] = $entry;
        // Title matches are a fallback; once we have plenty, stop scanning the
        // 21k-row commodity tail (code matches still take priority below).
        if (count($title_matches) >= $limit * 3) {
          // Keep going only if we still lack enough code matches.
          if (count($code_matches) >= $limit) {
            break;
          }
        }
      }
      if (count($code_matches) >= $limit) {
        break;
      }
    }

    // Code matches first (shorter codes = broader segments, naturally ordered),
    // then title matches, capped at $limit overall.
    return array_slice(array_merge($code_matches, $title_matches), 0, $limit);
  }

}
