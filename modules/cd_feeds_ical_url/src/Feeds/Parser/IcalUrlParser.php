<?php

declare(strict_types=1);

namespace Drupal\cd_feeds_ical_url\Feeds\Parser;

use Drupal\feeds_ical\Feeds\Parser\IcalParser;

/**
 * iCal parser that also exposes the VEVENT URL property as a mapping source.
 *
 * feeds_ical's parser already CAPTURES a VEVENT's URL — its parse loop sets
 * every additional VEVENT property onto the item (the `url` key lands via
 * johngrogg/ics-parser's additionalProperties; verified empirically). What it
 * does NOT do is advertise `url` in getMappingSources(), so the Feeds mapping
 * UI/config can't reference it. This subclass adds that one source, leaving
 * all parsing behaviour untouched, so an imported event's URL can map to
 * field_external_url (#77).
 *
 * @FeedsParser(
 *   id = "feeds_ical_url",
 *   title = @Translation("Ical Parser (with URL source)"),
 *   description = @Translation("Parse Ical Feed, exposing the VEVENT URL property as a mappable source."),
 *   form = {
 *      "configuration" = "Drupal\feeds_ical\Feeds\Parser\Form\IcalParserForm",
 *   },
 * )
 */
class IcalUrlParser extends IcalParser {

  /**
   * {@inheritdoc}
   */
  public function getMappingSources(): array {
    $sources = parent::getMappingSources();
    $sources['url'] = [
      'label' => $this->t('URL'),
      'suggestions' => [
        'targets' => ['field_external_url'],
      ],
    ];
    return $sources;
  }

}
