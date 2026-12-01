<?php

namespace Drupal\Tests\islandora_search_processor\Kernel;

use Drupal\controlled_access_terms\Plugin\search_api\processor\Property\TypedRelationFilteredProperty;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Typed Relation, role labels filtered by type" processor.
 *
 * For a typed relation field, it indexes the role labels (not the agents) of
 * the relations chosen in the index field's settings, in the item's language.
 * The fjt site indexes the instruments of its performers this way.
 *
 * @group islandora_search_processor
 */
#[RunTestsInSeparateProcesses]
class TypedRelationRoleLabelsFilteredTest extends IslandoraSearchProcessorKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language'];

  /**
   * {@inheritdoc}
   *
   * The settings of a role label index field (rel_types, bundle, base_field)
   * have no config schema: Search API looks it up under the property's name,
   * which contains the field's ID, so no schema file can match it. Neither
   * does controlled_access_terms have one for its own "filtered by type"
   * properties.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * The relations of field_performers on repository items (as on fjt).
   *
   * @var string[]
   */
  protected const PERFORMER_RELATIONS = [
    'relators:acc' => 'accordion',
    'relators:gui' => 'guitar',
    'relators:flu' => 'flute',
    'relators:sng' => 'singing',
  ];

  /**
   * The index field of the repository items' performer role labels.
   */
  protected const FIELD = 'performer_role_labels';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language']);

    $this->createTypedRelationField('node', 'islandora_object', 'field_performers', static::PERFORMER_RELATIONS);

    $this->index->addProcessor($this->container
      ->get('search_api.plugin_helper')
      ->createProcessorPlugin($this->index, 'typed_relation_role_labels_filtered'));
    // Singing is not an instrument.
    $this->addRoleLabelField(static::FIELD, 'node', 'islandora_object', 'field_performers', [
      'relators:acc',
      'relators:gui',
      'relators:flu',
    ]);
    $this->index->save();
  }

  /**
   * Each typed relation field config gets a property per datasource.
   */
  public function testPropertyDefinitions(): void {
    $processor = $this->index->getProcessor('typed_relation_role_labels_filtered');
    $this->assertNotNull($processor);
    $this->assertFalse($processor->isLocked());
    $this->assertSame([], $processor->getPropertyDefinitions());

    $properties = $processor->getPropertyDefinitions($this->index->getDatasource('entity:node'));
    $this->assertSame([
      'typed_relation_role_label_filter__node__islandora_object__field_linked_agent',
      'typed_relation_role_label_filter__node__islandora_object__field_performers',
    ], array_keys($properties));
    $property = $properties['typed_relation_role_label_filter__node__islandora_object__field_performers'];
    $this->assertInstanceOf(TypedRelationFilteredProperty::class, $property);
    $this->assertSame('Performers (filtered by type) [islandora_object]', (string) $property->getLabel());
    $this->assertSame('string', $property->getDataType());
    $this->assertTrue($property->isList());
    $this->assertSame('typed_relation_role_labels_filtered', $property->getProcessorId());
    $this->assertSame(static::PERFORMER_RELATIONS, $property->getSetting('options'));
    $this->assertSame('islandora_object', $property->getSetting('bundle'));
    $this->assertSame('field_performers', $property->getSetting('base_field'));

    // Terms have no typed relation field.
    $this->assertSame([], $processor->getPropertyDefinitions($this->index->getDatasource('entity:taxonomy_term')));

    // Changed settings require reindexing.
    $this->assertTrue($processor->requiresReindexing(['a' => 1], ['a' => 2]));
    $this->assertFalse($processor->requiresReindexing(['a' => 1], ['a' => 1]));
  }

  /**
   * The labels of the chosen roles are indexed, once per relation.
   */
  public function testRoleLabels(): void {
    $ann = $this->createTerm('Ann');
    $ben = $this->createTerm('Ben');
    $cat = $this->createTerm('Cat');
    $dan = $this->createTerm('Dan');
    $node = $this->createNode('A reel', [
      'field_performers' => $this->relations([
        [$ann, 'relators:acc'],
        [$ben, 'relators:sng'],
        [$cat, 'relators:gui'],
        [$dan, 'relators:acc'],
      ]),
    ]);
    $this->assertIndexedValues(['accordion', 'guitar', 'accordion'], $node, static::FIELD);
  }

  /**
   * Items without values, of another bundle or another type get nothing.
   */
  public function testNoValues(): void {
    $ann = $this->createTerm('Ann');
    $this->assertIndexedValues([], $this->createNode('No performers'), static::FIELD);
    $singer = $this->createNode('A song', [
      'field_performers' => $this->relations([[$ann, 'relators:sng']]),
    ]);
    $this->assertIndexedValues([], $singer, static::FIELD);
    // A relator the field doesn't know.
    $unknown = $this->createNode('Unknown', [
      'field_performers' => $this->relations([[$ann, 'relators:xyz']]),
    ]);
    $this->assertIndexedValues([], $unknown, static::FIELD);
    $this->assertIndexedValues([], $this->createNode('About', [], 'page'), static::FIELD);
  }

  /**
   * A relation to a deleted agent still has its role.
   */
  public function testDeletedAgent(): void {
    $ann = $this->createTerm('Ann');
    $node = $this->createNode('A reel', [
      'field_performers' => $this->relations([[$ann, 'relators:flu']]),
    ]);
    $ann->delete();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertIndexedValues(['flute'], $storage->load($node->id()), static::FIELD);
  }

  /**
   * Each bundle's field is indexed, whatever the order of the index fields.
   */
  public function testSeveralBundles(): void {
    NodeType::create(['type' => 'performance', 'name' => 'Performance'])->save();
    $this->createTypedRelationField('node', 'performance', 'field_performers', [
      'relators:sng' => 'vocals',
      'relators:dnc' => 'dance',
    ]);
    $this->addRoleLabelField('performance_roles', 'node', 'performance', 'field_performers', [
      'relators:sng',
      'relators:dnc',
    ]);
    $this->index->save();

    $ann = $this->createTerm('Ann');
    $ben = $this->createTerm('Ben');
    $reel = $this->createNode('A reel', [
      'field_performers' => $this->relations([[$ann, 'relators:acc']]),
    ]);
    $show = $this->createNode('A show', [
      'field_performers' => $this->relations([
        [$ann, 'relators:sng'],
        [$ben, 'relators:dnc'],
      ]),
    ], 'performance');

    $this->assertIndexedValues(['accordion'], $reel, static::FIELD);
    $this->assertIndexedValues([], $reel, 'performance_roles');
    $this->assertIndexedValues([], $show, static::FIELD);
    $this->assertIndexedValues(['vocals', 'dance'], $show, 'performance_roles');
  }

  /**
   * Typed relation fields of taxonomy terms are indexed too.
   */
  public function testTermField(): void {
    $this->createTypedRelationField('taxonomy_term', 'person', 'field_relationships', [
      'schema:knows' => 'knows',
      'schema:spouse' => 'spouse',
      'schema:parent' => 'parent',
    ]);
    $this->addRoleLabelField('person_relationships', 'taxonomy_term', 'person', 'field_relationships', [
      'schema:knows',
      'schema:spouse',
    ]);
    $this->index->save();

    $ann = $this->createTerm('Ann');
    $ben = $this->createTerm('Ben', 'person', [
      'field_relationships' => $this->relations([
        [$ann, 'schema:spouse'],
        [$ann, 'schema:parent'],
      ]),
    ]);
    $this->assertIndexedValues(['spouse'], $ben, 'person_relationships');
    $this->assertIndexedValues([], $ann, 'person_relationships');
  }

  /**
   * Labels are indexed in the item's language, without changing the site's.
   */
  public function testTranslatedLabels(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('language_manager')
      ->getLanguageConfigOverride('fr', 'field.field.node.islandora_object.field_performers')
      ->set('settings.rel_types', [
        'relators:acc' => 'accordéon',
        'relators:gui' => 'guitare',
        'relators:flu' => 'flûte',
        'relators:sng' => 'chant',
      ])
      ->save();

    $ann = $this->createTerm('Ann');
    $performers = $this->relations([
      [$ann, 'relators:acc'],
      [$ann, 'relators:flu'],
    ]);
    $english = $this->createNode('A reel', ['field_performers' => $performers]);
    $french = $this->createNode('Une gigue', [
      'langcode' => 'fr',
      'field_performers' => $performers,
    ]);

    $language_manager = $this->container->get('language_manager');
    $this->assertSame('en', $language_manager->getConfigOverrideLanguage()->getId());
    $this->assertIndexedValues(['accordéon', 'flûte'], $french, static::FIELD);
    // Indexing doesn't leave the site's config in the item's language.
    $this->assertSame('en', $language_manager->getConfigOverrideLanguage()->getId(), 'Config override language after indexing a French item.');
    $this->assertIndexedValues(['accordion', 'flute'], $english, static::FIELD);
    $this->assertIndexedValues(['accordéon', 'flûte'], $french, static::FIELD);
    $this->assertSame('en', $language_manager->getConfigOverrideLanguage()->getId());
  }

  /**
   * The values reach the search server and can be searched for.
   */
  public function testIndexing(): void {
    $ann = $this->createTerm('Ann');
    $ben = $this->createTerm('Ben');
    $this->createNode('Reel one', [
      'field_performers' => $this->relations([
        [$ann, 'relators:acc'],
        [$ben, 'relators:gui'],
      ]),
    ]);
    $this->createNode('Reel two', [
      'field_performers' => $this->relations([[$ben, 'relators:gui']]),
    ]);
    $this->createNode('Song', [
      'field_performers' => $this->relations([[$ann, 'relators:sng']]),
    ]);

    $this->index->reindex();
    // Three nodes and two terms.
    $this->assertSame(5, $this->index->indexItems());

    $this->assertSame(['Reel one', 'Reel two'], $this->search(static::FIELD, 'guitar'));
    $this->assertSame(['Reel one'], $this->search(static::FIELD, 'accordion'));
    $this->assertSame([], $this->search(static::FIELD, 'singing'));
  }

  /**
   * Adds a role label field to the index (the caller saves the index).
   *
   * @param string $field_id
   *   The index field.
   * @param string $entity_type_id
   *   The entity type of the typed relation field.
   * @param string $bundle
   *   Its bundle.
   * @param string $field_name
   *   Its name.
   * @param string[] $rel_types
   *   The relations to include.
   */
  protected function addRoleLabelField(string $field_id, string $entity_type_id, string $bundle, string $field_name, array $rel_types): void {
    $this->addIndexField(
      $field_id,
      "typed_relation_role_label_filter__{$entity_type_id}__{$bundle}__{$field_name}",
      "entity:$entity_type_id",
      [
        // Stored as the form's multiple select saves them.
        'rel_types' => array_combine($rel_types, $rel_types),
        'bundle' => $bundle,
        'base_field' => $field_name,
      ],
    );
  }

}
