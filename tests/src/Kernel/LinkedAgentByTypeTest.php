<?php

namespace Drupal\Tests\islandora_search_processor\Kernel;

use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\search_api\Processor\ProcessorPropertyInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Linked Agent by Type" processor.
 *
 * It indexes the names of the agents in field_linked_agent into one field per
 * MARC relator (s_islandora_linked_agent_aut for authors, ...).
 *
 * @group islandora_search_processor
 */
#[RunTestsInSeparateProcesses]
class LinkedAgentByTypeTest extends IslandoraSearchProcessorKernelTestBase {

  /**
   * The relators that get an index field in these tests.
   *
   * @var string[]
   */
  protected const ROLES = ['aut', 'edt', 'pbl'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The processor is locked: it is enabled on every index without being
    // added to it.
    foreach (static::ROLES as $role) {
      $this->addIndexField("agent_$role", "s_islandora_linked_agent_$role");
    }
    $this->index->save();
  }

  /**
   * The processor is enabled on every index and adds one property per role.
   */
  public function testPropertyDefinitions(): void {
    $processor = $this->index->getProcessor('linked_agent_by_type');
    $this->assertNotNull($processor);
    $this->assertTrue($processor->isLocked());
    $this->assertFalse($processor->isHidden());

    $properties = $processor->getPropertyDefinitions();
    $this->assertCount(271, $properties);
    $property = $properties['s_islandora_linked_agent_aut'];
    $this->assertInstanceOf(ProcessorPropertyInterface::class, $property);
    $this->assertSame('Agent By Role: Author (aut)', (string) $property->getLabel());
    $this->assertSame('string', $property->getDataType());
    $this->assertTrue($property->isList());
    $this->assertSame('linked_agent_by_type', $property->getProcessorId());
    $this->assertSame('Agent By Role: Translator (trl)', (string) $properties['s_islandora_linked_agent_trl']->getLabel());

    // Every property is named after a three-letter MARC relator code.
    foreach (array_keys($properties) as $name) {
      $this->assertMatchesRegularExpression('/^s_islandora_linked_agent_[a-z]{3}$/', $name);
    }
    $this->assertSame('Agent By Role: Binding designer (bdd)', (string) $properties['s_islandora_linked_agent_bdd']->getLabel());
    $this->assertSame('Agent By Role: Publishing director (pbd)', (string) $properties['s_islandora_linked_agent_pbd']->getLabel());

    // Nothing per datasource.
    $this->assertSame([], $processor->getPropertyDefinitions($this->index->getDatasource('entity:node')));
  }

  /**
   * Agents are indexed by name in the field of their role.
   */
  public function testAgentsByRole(): void {
    $alice = $this->createTerm('Alice Smith');
    $bob = $this->createTerm('Bob Jones');
    $carol = $this->createTerm('Carol White');
    $press = $this->createTerm('University Press', 'corporate_body');
    $node = $this->createNode('A book', [
      'field_linked_agent' => $this->relations([
        [$alice, 'relators:aut'],
        [$press, 'relators:pbl'],
        [$bob, 'relators:aut'],
        [$carol, 'relators:edt'],
        [$alice, 'relators:edt'],
      ]),
    ]);

    $this->assertIndexedValues(['Alice Smith', 'Bob Jones'], $node, 'agent_aut');
    $this->assertIndexedValues(['Carol White', 'Alice Smith'], $node, 'agent_edt');
    $this->assertIndexedValues(['University Press'], $node, 'agent_pbl');
  }

  /**
   * The relators bdd and pbd get their own fields like any other.
   */
  public function testBindingDesignerAndPublishingDirector(): void {
    $this->addIndexField('agent_bdd', 's_islandora_linked_agent_bdd');
    $this->addIndexField('agent_pbd', 's_islandora_linked_agent_pbd');
    $this->index->save();

    $binder = $this->createTerm('Bea Binder');
    $director = $this->createTerm('Dan Director');
    $node = $this->createNode('A bound book', [
      'field_linked_agent' => $this->relations([
        [$binder, 'relators:bdd'],
        [$director, 'relators:pbd'],
      ]),
    ]);

    $this->assertIndexedValues(['Bea Binder'], $node, 'agent_bdd');
    $this->assertIndexedValues(['Dan Director'], $node, 'agent_pbd');
    $this->assertIndexedValues([], $node, 'agent_aut');
  }

  /**
   * Items without agents, or without the field, get no values.
   */
  public function testWithoutAgents(): void {
    $empty = $this->createNode('No agents');
    $page = $this->createNode('About', [], 'page');
    $term = $this->createTerm('A term');
    foreach (static::ROLES as $role) {
      $this->assertIndexedValues([], $empty, "agent_$role");
      $this->assertIndexedValues([], $page, "agent_$role");
      $this->assertIndexedValues([], $term, "agent_$role");
    }
  }

  /**
   * Deleted agents are skipped, unknown relators are ignored.
   */
  public function testDeletedAgentsAndUnknownRelators(): void {
    $alice = $this->createTerm('Alice Smith');
    $gone = $this->createTerm('Deleted Person');
    $bob = $this->createTerm('Bob Jones');
    $node = $this->createNode('A book', [
      'field_linked_agent' => $this->relations([
        [$gone, 'relators:aut'],
        [$alice, 'relators:aut'],
        // Not a relator of the field, nor a MARC relator.
        [$bob, 'relators:xyz'],
        // Another vocabulary's prefix.
        [$bob, 'schema:author'],
      ]),
    ]);
    $gone->delete();
    $node = $this->reloadNode($node->id());

    $this->assertIndexedValues(['Alice Smith'], $node, 'agent_aut');
    foreach (['edt', 'pbl'] as $role) {
      $this->assertIndexedValues([], $node, "agent_$role");
    }
  }

  /**
   * The relator code is matched case-insensitively.
   */
  public function testRelatorCase(): void {
    $alice = $this->createTerm('Alice Smith');
    $node = $this->createNode('A book', [
      'field_linked_agent' => $this->relations([[$alice, 'relators:AUT']]),
    ]);
    $this->assertIndexedValues(['Alice Smith'], $node, 'agent_aut');
  }

  /**
   * Unpublished items and agents are indexed like published ones.
   *
   * Hiding unpublished items is left to Search API's "Entity status" and
   * "Content access" processors.
   */
  public function testUnpublished(): void {
    $hidden = $this->createTerm('Hidden Person', 'person', ['status' => 0]);
    $node = $this->createNode('Draft', [
      'status' => 0,
      'field_linked_agent' => $this->relations([[$hidden, 'relators:aut']]),
    ]);
    $this->assertIndexedValues(['Hidden Person'], $node, 'agent_aut');
  }

  /**
   * Agents of other entity types are indexed too.
   *
   * Some sites have a typed relation field_linked_agent on taxonomy terms.
   */
  public function testTypedRelationOnTerms(): void {
    $this->createTypedRelationField('taxonomy_term', 'corporate_body', 'field_linked_agent', static::LINKED_AGENT_RELATIONS);
    $founder = $this->createTerm('Founder');
    $org = $this->createTerm('An organization', 'corporate_body', [
      'field_linked_agent' => $this->relations([[$founder, 'relators:ctb']]),
    ]);
    $this->addIndexField('agent_ctb', 's_islandora_linked_agent_ctb');
    $this->index->save();

    $this->assertIndexedValues(['Founder'], $org, 'agent_ctb');
    $this->assertIndexedValues([], $org, 'agent_aut');
  }

  /**
   * A field_linked_agent that is a plain entity reference adds nothing.
   *
   * On drrp-dragomans, taxonomy terms have an entity reference (not a typed
   * relation) field named field_linked_agent.
   */
  public function testEntityReferenceField(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_linked_agent',
      'entity_type' => 'entity_test',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_linked_agent',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'label' => 'Linked agent',
    ])->save();
    $this->index->addDatasource($this->container
      ->get('search_api.plugin_helper')
      ->createDatasourcePlugin($this->index, 'entity:entity_test'));
    $this->index->save();

    $alice = $this->createTerm('Alice Smith');
    $entity = EntityTest::create([
      'name' => 'Not a typed relation',
      'field_linked_agent' => [['target_id' => $alice->id()]],
    ]);
    $entity->save();

    // Without PHP warnings or deprecations ("Undefined array key").
    $messages = [];
    set_error_handler(function (int $level, string $message) use (&$messages): bool {
      $messages[] = $message;
      return TRUE;
    });
    try {
      foreach (static::ROLES as $role) {
        $this->assertIndexedValues([], $entity, "agent_$role");
      }
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], $messages, implode("\n", $messages));
  }

  /**
   * The values reach the search server and can be searched for.
   */
  public function testIndexing(): void {
    $alice = $this->createTerm('Alice Smith');
    $bob = $this->createTerm('Bob Jones');
    $press = $this->createTerm('University Press', 'corporate_body');
    $this->createNode('First book', [
      'field_linked_agent' => $this->relations([
        [$alice, 'relators:aut'],
        [$press, 'relators:pbl'],
      ]),
    ]);
    $this->createNode('Second book', [
      'field_linked_agent' => $this->relations([
        [$bob, 'relators:aut'],
        [$alice, 'relators:edt'],
        [$press, 'relators:pbl'],
      ]),
    ]);
    $this->createNode('No agents');

    $this->index->reindex();
    // Three nodes and three terms.
    $this->assertSame(6, $this->index->indexItems());

    $this->assertSame(['First book'], $this->search('agent_aut', 'Alice Smith'));
    $this->assertSame(['Second book'], $this->search('agent_edt', 'Alice Smith'));
    $this->assertSame(['First book', 'Second book'], $this->search('agent_pbl', 'University Press'));
    $this->assertSame([], $this->search('agent_aut', 'University Press'));
  }

  /**
   * Loads a node without the static cache.
   *
   * @param int|string $nid
   *   The node ID.
   *
   * @return \Drupal\node\NodeInterface
   *   The node.
   */
  protected function reloadNode($nid) {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$nid]);
    return $storage->load($nid);
  }

}
