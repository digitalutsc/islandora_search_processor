<?php

namespace Drupal\Tests\islandora_search_processor\Functional;

use Drupal\search_api\Entity\Index;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\islandora_search_processor\Traits\IslandoraSearchProcessorTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the processors in the Search API index admin pages.
 *
 * The islandora_search_processor_test module keeps PHP 8.4+ deprecations in
 * controlled_access_terms' own processors out of the results.
 *
 * @group islandora_search_processor
 */
#[RunTestsInSeparateProcesses]
class IndexUiTest extends BrowserTestBase {

  use IslandoraSearchProcessorTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'taxonomy',
    'search_api',
    'search_api_db',
    'controlled_access_terms',
    'islandora_search_processor',
    'islandora_search_processor_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   *
   * The settings of a role label index field have no config schema (see
   * TypedRelationRoleLabelsFilteredTest).
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * The base path of the index's admin pages.
   */
  protected const INDEX_PATH = 'admin/config/search/search-api/index/islandora';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpRepository();
    $this->createTypedRelationField('node', 'islandora_object', 'field_performers', [
      'relators:acc' => 'accordion',
      'relators:gui' => 'guitar',
      'relators:sng' => 'singing',
    ]);
    $this->index->addProcessor($this->container
      ->get('search_api.plugin_helper')
      ->createProcessorPlugin($this->index, 'typed_relation_role_labels_filtered'));
    $this->addIndexField('performer_role_labels', 'typed_relation_role_label_filter__node__islandora_object__field_performers', 'entity:node', [
      'rel_types' => ['relators:acc' => 'relators:acc'],
      'bundle' => 'islandora_object',
      'base_field' => 'field_performers',
    ]);
    $this->addIndexField('agent_aut', 's_islandora_linked_agent_aut');
    $this->index->save();

    $this->drupalLogin($this->drupalCreateUser(['administer search_api']));
  }

  /**
   * The processors page lists both processors.
   */
  public function testProcessorsPage(): void {
    $this->drupalGet(static::INDEX_PATH . '/processors');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Typed Relation, role labels filtered by type');
    $this->assertSession()->pageTextContains('Filter Typed Relation fields by type and role labels');
    $this->assertSession()->checkboxChecked('status[typed_relation_role_labels_filtered]');
    // The locked processor is enabled and can't be switched off.
    $this->assertSession()->pageTextContains('Linked Agent by Type');
    $this->assertSession()->checkboxChecked('status[linked_agent_by_type]');
    $this->assertTrue($this->assertSession()
      ->fieldExists('status[linked_agent_by_type]')
      ->hasAttribute('disabled'));
  }

  /**
   * The "Add fields" page offers the processors' properties.
   */
  public function testAddFieldsPage(): void {
    $this->drupalGet(static::INDEX_PATH . '/fields/add/nojs');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Agent By Role: Author (aut)');
    $this->assertSession()->pageTextContains('Agent By Role: Binding designer (bdd)');
    $this->assertSession()->pageTextContains('Agent By Role: Writer of preface (wpr)');
    $this->assertSession()->pageTextContains('Performers (filtered by type) [islandora_object]');
    $this->assertSession()->pageTextContains('Linked agent (filtered by type) [islandora_object]');

    $this->drupalGet(static::INDEX_PATH . '/fields');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldValueEquals('fields[performer_role_labels][id]', 'performer_role_labels');
    $this->assertSession()->fieldValueEquals('fields[agent_aut][id]', 'agent_aut');
  }

  /**
   * The role label field's settings choose the relations to index.
   */
  public function testRoleLabelFieldSettings(): void {
    $this->drupalGet(static::INDEX_PATH . '/fields/edit/performer_role_labels');
    $this->assertSession()->statusCodeEquals(200);
    $select = $this->assertSession()->selectExists('Relations to include');
    $options = [];
    foreach ($select->findAll('css', 'option') as $option) {
      $options[$option->getValue()] = $option->getText();
    }
    $this->assertSame([
      'relators:acc' => 'accordion',
      'relators:gui' => 'guitar',
      'relators:sng' => 'singing',
    ], $options, json_encode($options));
    $this->assertTrue($select->find('css', 'option[value="relators:acc"]')->isSelected());
    $this->assertFalse($select->find('css', 'option[value="relators:gui"]')->isSelected());

    $this->submitForm([
      'rel_types[]' => ['relators:acc', 'relators:gui'],
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('The field configuration was successfully saved.');
    // Search API keeps field changes until they are saved on the fields page.
    $this->assertSession()->addressEquals(static::INDEX_PATH . '/fields');
    $this->submitForm([], 'Save changes');
    $this->assertSession()->statusCodeEquals(200);

    $field = $this->reloadIndex()->getField('performer_role_labels');
    $configuration = $field->getConfiguration();
    $this->assertSame([
      'relators:acc' => 'relators:acc',
      'relators:gui' => 'relators:gui',
    ], $configuration['rel_types'], json_encode($configuration));
    $this->assertSame('islandora_object', $configuration['bundle']);
    $this->assertSame('field_performers', $configuration['base_field']);
  }

  /**
   * The index page's "Index now" indexes the values for searching.
   */
  public function testIndexNow(): void {
    $alice = $this->createTerm('Alice Smith');
    $bob = $this->createTerm('Bob Jones');
    $this->drupalCreateNode([
      'type' => 'islandora_object',
      'title' => 'First reel',
      'field_linked_agent' => $this->relations([[$alice, 'relators:aut']]),
      'field_performers' => $this->relations([
        [$alice, 'relators:acc'],
        [$bob, 'relators:sng'],
      ]),
    ]);
    $this->drupalCreateNode([
      'type' => 'islandora_object',
      'title' => 'Second reel',
      'field_linked_agent' => $this->relations([[$bob, 'relators:aut']]),
      'field_performers' => $this->relations([[$bob, 'relators:gui']]),
    ]);
    $this->drupalCreateNode(['type' => 'page', 'title' => 'About']);

    $this->drupalGet(static::INDEX_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([], 'Index now');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Successfully indexed 5 items.');

    $this->index = $this->reloadIndex();
    $this->assertSame(['First reel'], $this->search('agent_aut', 'Alice Smith'));
    $this->assertSame(['Second reel'], $this->search('agent_aut', 'Bob Jones'));
    $this->assertSame(['First reel'], $this->search('performer_role_labels', 'accordion'));
    $this->assertSame([], $this->search('performer_role_labels', 'singing'));
  }

  /**
   * Loads the index from storage.
   *
   * @return \Drupal\search_api\IndexInterface
   *   The index.
   */
  protected function reloadIndex() {
    $this->container->get('config.factory')->reset('search_api.index.islandora');
    $this->container->get('entity_type.manager')
      ->getStorage('search_api_index')
      ->resetCache(['islandora']);
    return Index::load('islandora');
  }

}
