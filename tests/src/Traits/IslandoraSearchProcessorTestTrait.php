<?php

namespace Drupal\Tests\islandora_search_processor\Traits;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Item\Field;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;

/**
 * Creates typed relation fields, agents and Search API index fields.
 *
 * Sets up what an Islandora site has: a "Repository Item" content type with a
 * typed relation field_linked_agent to person and corporate body terms, a
 * "Basic page" content type without it, and a Search API index of nodes and
 * taxonomy terms on a database server (no Solr).
 */
trait IslandoraSearchProcessorTestTrait {

  /**
   * The relations of field_linked_agent on repository items.
   *
   * @var string[]
   */
  protected const LINKED_AGENT_RELATIONS = [
    'relators:aut' => 'Author',
    'relators:edt' => 'Editor',
    'relators:pbl' => 'Publisher',
    'relators:bdd' => 'Binding designer',
    'relators:pbd' => 'Publishing director',
    'relators:ctb' => 'Contributor',
  ];

  /**
   * The search server.
   *
   * @var \Drupal\search_api\ServerInterface
   */
  protected $server;

  /**
   * The search index.
   *
   * @var \Drupal\search_api\IndexInterface
   */
  protected $index;

  /**
   * Creates the content types, vocabularies, server and index.
   */
  protected function setUpRepository(): void {
    NodeType::create([
      'type' => 'islandora_object',
      'name' => 'Repository Item',
    ])->save();
    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    foreach (['person' => 'Person', 'corporate_body' => 'Corporate Body'] as $vid => $name) {
      Vocabulary::create(['vid' => $vid, 'name' => $name])->save();
    }

    $this->createTypedRelationField('node', 'islandora_object', 'field_linked_agent', static::LINKED_AGENT_RELATIONS);

    $this->server = Server::create([
      'id' => 'database',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => [
        'min_chars' => 1,
        'database' => 'default:default',
      ],
    ]);
    $this->server->save();

    $this->index = Index::create([
      'id' => 'islandora',
      'name' => 'Islandora',
      'status' => TRUE,
      'server' => 'database',
      'datasource_settings' => [
        'entity:node' => [],
        'entity:taxonomy_term' => [],
      ],
      'tracker_settings' => ['default' => []],
      'options' => ['index_directly' => FALSE],
    ]);
    $this->addIndexField('title', 'title', 'entity:node');
    $this->index->save();
  }

  /**
   * Creates a typed relation field to person and corporate body terms.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param string $field_name
   *   The field name.
   * @param string[] $rel_types
   *   The relations, labels keyed by relator.
   */
  protected function createTypedRelationField(string $entity_type_id, string $bundle, string $field_name, array $rel_types): void {
    if (!FieldStorageConfig::loadByName($entity_type_id, $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type_id,
        'type' => 'typed_relation',
        'settings' => ['target_type' => 'taxonomy_term'],
        'cardinality' => -1,
      ])->save();
    }
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type_id,
      'bundle' => $bundle,
      'label' => ucfirst(str_replace(['field_', '_'], ['', ' '], $field_name)),
      'settings' => [
        'handler' => 'default:taxonomy_term',
        'handler_settings' => [
          'target_bundles' => [
            'person' => 'person',
            'corporate_body' => 'corporate_body',
          ],
        ],
        'rel_types' => $rel_types,
      ],
    ])->save();
  }

  /**
   * Adds a field to the index (the caller saves the index).
   *
   * @param string $field_id
   *   The field identifier.
   * @param string $property_path
   *   The property path.
   * @param string|null $datasource_id
   *   The datasource, or NULL for a general property.
   * @param array $configuration
   *   The field configuration.
   */
  protected function addIndexField(string $field_id, string $property_path, ?string $datasource_id = NULL, array $configuration = []): void {
    $field = new Field($this->index, $field_id);
    $field->setType('string');
    $field->setPropertyPath($property_path);
    $field->setDatasourceId($datasource_id);
    $field->setLabel($field_id);
    $field->setConfiguration($configuration);
    $this->index->addField($field);
  }

  /**
   * Creates a term.
   *
   * @param string $name
   *   The name.
   * @param string $vid
   *   The vocabulary.
   * @param array $values
   *   Other values.
   *
   * @return \Drupal\taxonomy\TermInterface
   *   The saved term.
   */
  protected function createTerm(string $name, string $vid = 'person', array $values = []): TermInterface {
    $term = Term::create(['vid' => $vid, 'name' => $name] + $values);
    $term->save();
    return $term;
  }

  /**
   * Builds typed relation field values.
   *
   * @param array $relations
   *   Pairs of [term, relator].
   *
   * @return array
   *   The field values.
   */
  protected function relations(array $relations): array {
    $values = [];
    foreach ($relations as [$term, $rel_type]) {
      $values[] = [
        'target_id' => $term instanceof TermInterface ? $term->id() : $term,
        'rel_type' => $rel_type,
      ];
    }
    return $values;
  }

  /**
   * Searches the index for a field value.
   *
   * @param string $field_id
   *   The index field.
   * @param string $value
   *   The value.
   *
   * @return string[]
   *   The labels of the items found, sorted.
   */
  protected function search(string $field_id, string $value): array {
    $results = $this->index->query()
      ->addCondition($field_id, $value)
      ->execute();
    $labels = [];
    foreach ($results->getResultItems() as $item) {
      $labels[] = $item->getOriginalObject()->getValue()->label();
    }
    sort($labels);
    return $labels;
  }

}
