<?php

declare(strict_types=1);

namespace Drupal\cd_unspsc_autocomplete\Controller;

use Drupal\cd_unspsc_autocomplete\UnspscDataLoader;
use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Autocomplete endpoint for UNSPSC product/service codes (#106 item 8).
 *
 * Returns the core jQuery-autocomplete shape consumed by Drupal's
 * `#autocomplete_route_name` mechanism: a JSON array of {value, label}. The
 * `value` is the UNSPSC code (what lands in the textfield); the `label` is
 * "code — title (Level)" for the dropdown, where Level is Segment/Family/
 * Class/Commodity so the user can tell the granularity apart.
 */
final class UnspscAutocompleteController extends ControllerBase implements ContainerInjectionInterface {

  public function __construct(
    private readonly UnspscDataLoader $dataLoader,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('cd_unspsc_autocomplete.data_loader'));
  }

  /**
   * Handle GET /unspsc/autocomplete?q=<query>.
   */
  public function handle(Request $request): JsonResponse {
    $query = (string) $request->query->get('q', '');
    $matches = [];
    foreach ($this->dataLoader->match($query) as $entry) {
      $code = (string) $entry['code'];
      $title = (string) $entry['title'];
      $level = (string) ($entry['description'] ?? '');
      $label = $code . ' — ' . $title . ($level !== '' ? " ({$level})" : '');
      $matches[] = [
        'value' => $code,
        // Html::escape because the autocomplete JS injects label as HTML.
        'label' => Html::escape($label),
      ];
    }
    return new JsonResponse($matches);
  }

}
