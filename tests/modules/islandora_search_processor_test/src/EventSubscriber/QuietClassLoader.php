<?php

namespace Drupal\islandora_search_processor_test\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Loads controlled_access_terms' processor classes with deprecations off.
 *
 * Controlled Access Terms 2.6.0's EDTFYear, ReverseTypedRelationReferences
 * and TypedRelationFiltered processors have implicitly nullable parameters,
 * which PHP 8.4 and 8.5 deprecate when they compile the file. Search API
 * creates every processor plugin when an index's processors are loaded, so
 * a test site reports that deprecation as an error on whichever page first
 * does so, whatever this module does. Loading the classes first, with
 * E_DEPRECATED off, keeps them out of the test results; everything else is
 * still reported.
 */
class QuietClassLoader implements EventSubscriberInterface {

  /**
   * The classes whose files PHP 8.4+ deprecates.
   */
  const CLASSES = [
    'Drupal\controlled_access_terms\Plugin\search_api\processor\EDTFYear',
    'Drupal\controlled_access_terms\Plugin\search_api\processor\ReverseTypedRelationReferences',
    'Drupal\controlled_access_terms\Plugin\search_api\processor\TypedRelationFiltered',
  ];

  /**
   * Loads the classes before the request is handled.
   */
  public function onRequest(): void {
    $level = error_reporting();
    error_reporting($level & ~E_DEPRECATED);
    foreach (static::CLASSES as $class) {
      class_exists($class);
    }
    error_reporting($level);
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['onRequest', 1000]];
  }

}
