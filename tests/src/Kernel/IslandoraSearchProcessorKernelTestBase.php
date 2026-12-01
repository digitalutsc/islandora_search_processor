<?php

namespace Drupal\Tests\islandora_search_processor\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\Tests\islandora_search_processor\Traits\IslandoraSearchProcessorTestTrait;

/**
 * Base class for the Islandora Search Processor kernel tests.
 *
 * Sets up what an Islandora site has: a "Repository Item" content type with a
 * typed relation field_linked_agent to person and corporate body terms, a
 * "Basic page" content type without it, and a Search API index of nodes and
 * taxonomy terms on a database server (no Solr).
 */
abstract class IslandoraSearchProcessorKernelTestBase extends EntityKernelTestBase {

  use IslandoraSearchProcessorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'taxonomy',
    'token',
    'geolocation',
    'controlled_access_terms',
    'search_api',
    'search_api_db',
    'islandora_search_processor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['node', 'taxonomy', 'search_api']);

    $this->setUpRepository();
  }

  /**
   * Creates a node.
   *
   * @param string $title
   *   The title.
   * @param array $values
   *   Other values, e.g. field_linked_agent.
   * @param string $type
   *   The content type.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  protected function createNode(string $title, array $values = [], string $type = 'islandora_object'): NodeInterface {
    $node = Node::create(['type' => $type, 'title' => $title] + $values);
    $node->save();
    return $node;
  }

  /**
   * Returns the values an index field gets when the entity is indexed.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity (in the language to index).
   * @param string $field_id
   *   The index field.
   *
   * @return array
   *   The field values.
   */
  protected function indexedValues(ContentEntityInterface $entity, string $field_id): array {
    $datasource_id = 'entity:' . $entity->getEntityTypeId();
    $item_id = Utility::createCombinedId($datasource_id, $entity->id() . ':' . $entity->language()->getId());
    $item = $this->container->get('search_api.fields_helper')
      ->createItemFromObject($this->index, $entity->getTypedData(), $item_id);
    $field = $item->getField($field_id);
    $this->assertNotNull($field, "The index has the field $field_id.");
    return $field->getValues();
  }

  /**
   * Asserts the values an index field gets when the entity is indexed.
   *
   * @param array $expected
   *   The expected values, in order.
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity (in the language to index).
   * @param string $field_id
   *   The index field.
   */
  protected function assertIndexedValues(array $expected, ContentEntityInterface $entity, string $field_id): void {
    $actual = $this->indexedValues($entity, $field_id);
    $this->assertSame($expected, $actual, sprintf(
      '%s of "%s": %s',
      $field_id,
      $entity->label(),
      json_encode($actual, JSON_UNESCAPED_UNICODE),
    ));
  }

}
