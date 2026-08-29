<?php

declare(strict_types=1);

/**
 * @file
 * Minimal stand-in for feeds_ical's IcalParser, for pure unit testing.
 *
 * IcalUrlParser is a thin subclass of
 * Drupal\feeds_ical\Feeds\Parser\IcalParser. That real class lives in the
 * contrib feeds_ical module and drags in the Feeds/Drupal plugin stack, so it
 * can't be loaded in a kernel-free unit test. This stub declares just the two
 * members the subclass-under-test actually calls — getMappingSources() (which
 * IcalUrlParser invokes via parent::) and t() (the StringTranslationTrait
 * helper) — so PHP resolves IcalUrlParser's `extends IcalParser` to this and
 * the REAL IcalUrlParser::getMappingSources() logic can be exercised.
 *
 * The bootstrap requires this BEFORE the autoloader is asked for the class, so
 * the real contrib class (if ever present) is never reached during the test.
 * Kept deliberately tiny: if upstream's signature drifts, the live module
 * fails to load (caught on deploy + by the calendar e2e specs), not silently
 * here.
 */

namespace Drupal\feeds_ical\Feeds\Parser;

if (!class_exists(IcalParser::class, FALSE)) {

  /**
   * Stub parent providing a representative source set + a literal-return t().
   */
  class IcalParser {

    /**
     * A representative subset of the sources the real parser advertises.
     */
    public function getMappingSources(): array {
      return [
        'summary' => ['label' => 'Summary'],
        'dtstart' => ['label' => 'Start'],
        'dtend' => ['label' => 'End'],
      ];
    }

    /**
     * Stand-in for the StringTranslationTrait::t() the real class mixes in.
     */
    public function t($string, array $args = [], array $options = []) {
      return $string;
    }

  }

}
