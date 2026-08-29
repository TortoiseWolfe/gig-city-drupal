<?php

declare(strict_types=1);

namespace Drupal\cd_event_ics\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Emits RFC 5545 VCALENDAR output for event nodes.
 *
 * Two routes:
 *   /events/ics            — full subscription feed (all current + future events)
 *   /events/{node}/ics     — single event download
 *
 * Anonymous-accessible. Calendar apps (Apple Calendar, Google Calendar)
 * follow webcal:// or https:// URLs and re-fetch on a per-app interval.
 */
final class IcsController extends ControllerBase {

  /**
   * Full-feed endpoint at /events/ics.
   */
  public function feed(): Response {
    $now = (new \DateTimeImmutable('now'))->getTimestamp();

    $nids = $this->entityTypeManager()->getStorage('node')->getQuery()
      ->condition('type', 'event')
      ->condition('status', 1)
      ->condition('field_when.end_value', $now, '>=')
      ->accessCheck(TRUE)
      ->sort('field_when.value', 'ASC')
      ->execute();

    $nodes = $nids
      ? $this->entityTypeManager()->getStorage('node')->loadMultiple($nids)
      : [];

    return $this->respond($this->buildCalendar($nodes, 'example.org Events'), 'gigcity-digital-events.ics');
  }

  /**
   * Per-event endpoint at /events/{node}/ics.
   */
  public function single(NodeInterface $node): Response {
    if ($node->bundle() !== 'event' || !$node->isPublished()) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
    $filename = preg_replace('/[^a-z0-9-]+/i', '-', $node->label()) . '.ics';
    return $this->respond($this->buildCalendar([$node], 'example.org Event'), $filename);
  }

  /**
   * Renders one or more event nodes as a single VCALENDAR document.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   * @param string $calendar_name
   */
  private function buildCalendar(array $nodes, string $calendar_name): string {
    $host = \Drupal::request()->getHttpHost();
    $now_utc = gmdate('Ymd\THis\Z');

    $lines = [
      'BEGIN:VCALENDAR',
      'VERSION:2.0',
      'PRODID:-//example.org//Events//EN',
      'CALSCALE:GREGORIAN',
      'METHOD:PUBLISH',
      'X-WR-CALNAME:' . $this->escapeText($calendar_name),
      'X-WR-TIMEZONE:America/New_York',
    ];

    foreach ($nodes as $node) {
      foreach ($node->get('field_when')->getValue() as $when) {
        $start = (int) ($when['value'] ?? 0);
        $end = (int) ($when['end_value'] ?? $start);
        if (!$start) {
          continue;
        }
        $uid = $node->uuid() . '-' . $start . '@' . $host;

        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:' . $uid;
        $lines[] = 'DTSTAMP:' . $now_utc;
        $lines[] = 'DTSTART:' . gmdate('Ymd\THis\Z', $start);
        $lines[] = 'DTEND:' . gmdate('Ymd\THis\Z', $end);
        $lines[] = 'SUMMARY:' . $this->escapeText((string) $node->label());

        $description = $this->plainSummary($node);
        if ($description !== '') {
          $lines[] = 'DESCRIPTION:' . $this->escapeText($description);
        }

        if ($node->hasField('field_place') && !$node->get('field_place')->isEmpty()) {
          $lines[] = 'LOCATION:' . $this->escapeText((string) $node->get('field_place')->value);
        }

        $url = '';
        if ($node->hasField('field_external_url') && !$node->get('field_external_url')->isEmpty()) {
          $url = (string) $node->get('field_external_url')->uri;
        }
        if ($url === '') {
          $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
        }
        $lines[] = 'URL:' . $url;
        $lines[] = 'END:VEVENT';
      }
    }

    $lines[] = 'END:VCALENDAR';
    // RFC 5545 requires CRLF line endings.
    return implode("\r\n", $lines) . "\r\n";
  }

  /**
   * Escapes RFC 5545 TEXT values: backslash, semicolon, comma, newline.
   */
  private function escapeText(string $value): string {
    $value = str_replace(["\\", ";", ","], ["\\\\", "\\;", "\\,"], $value);
    return preg_replace('/\r?\n/', '\\n', $value);
  }

  /**
   * Strips body markup down to a one-paragraph summary.
   */
  private function plainSummary(NodeInterface $node): string {
    if (!$node->hasField('body') || $node->get('body')->isEmpty()) {
      return '';
    }
    $text = trim(strip_tags((string) $node->get('body')->value));
    $text = preg_replace('/\s+/u', ' ', $text);
    if (mb_strlen($text) > 500) {
      $text = mb_substr($text, 0, 497) . '…';
    }
    return $text;
  }

  /**
   * Builds the HTTP response with iCalendar content type + Content-Disposition.
   */
  private function respond(string $body, string $filename): Response {
    $response = new Response($body);
    $response->headers->set('Content-Type', 'text/calendar; charset=utf-8');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    $response->headers->set('Cache-Control', 'public, max-age=900');
    return $response;
  }

}
