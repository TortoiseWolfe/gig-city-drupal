<?php

declare(strict_types=1);

namespace Drupal\cd_naics_autocomplete\Controller;

use Drupal\cd_naics_autocomplete\NaicsDataLoader;
use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Autocomplete endpoint for 2017 NAICS industry codes (#106).
 *
 * Returns the core jQuery-autocomplete shape consumed by Drupal's
 * `#autocomplete_route_name` mechanism: a JSON array of {value, label}. The
 * `value` is the NAICS code (what lands in the textfield — the sector fields
 * ask for "3-digit NAICS code preferred"); the `label` is "code — title" for
 * the dropdown. Both are HTML-escaped (label is rendered as markup by the
 * autocomplete widget).
 */
final class NaicsAutocompleteController extends ControllerBase implements ContainerInjectionInterface {

  public function __construct(
    private readonly NaicsDataLoader $dataLoader,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('cd_naics_autocomplete.data_loader'));
  }

  /**
   * Handle GET /naics/autocomplete?q=<query>.
   */
  public function handle(Request $request): JsonResponse {
    // Core's autocomplete widget sends the typed string in the `q` parameter.
    $query = (string) $request->query->get('q', '');
    $matches = [];
    foreach ($this->dataLoader->match($query) as $entry) {
      $code = (string) $entry['code'];
      $title = (string) $entry['title'];
      $matches[] = [
        'value' => $code,
        // Html::escape because the autocomplete JS injects label as HTML.
        'label' => Html::escape($code . ' — ' . $title),
      ];
    }
    return new JsonResponse($matches);
  }

}
