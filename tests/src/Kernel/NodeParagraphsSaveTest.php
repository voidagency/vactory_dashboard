<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\Traits\DashboardHttpTrait;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The paragraphs saved with a node of the dashboard (Redmine #73372).
 *
 * The save of a node only updates the paragraphs of that node, top level and
 * nested: another paragraph id sent by the editor gives a new paragraph.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class NodeParagraphsSaveTest extends KernelTestBase {

  use DashboardHttpTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'image',
    'media',
    'text',
    'node',
    'path',
    'path_alias',
    'pathauto',
    'taxonomy',
    'block',
    'block_content',
    'language',
    'locale',
    'content_translation',
    'token',
    'metatag',
    'twig_tweak',
    'entity_reference_revisions',
    'paragraphs',
    'vactory_dashboard',
  ];

  /**
   * The node of another user, with its paragraph and tab.
   */
  protected NodeInterface $otherNode;

  /**
   * The multiple paragraph of the other node.
   */
  protected ParagraphInterface $otherParagraph;

  /**
   * The tab of the multiple paragraph of the other node.
   */
  protected ParagraphInterface $otherTab;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('paragraph');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'filter', 'node', 'pathauto', 'vactory_dashboard']);
    user_role_grant_permissions(RoleInterface::AUTHENTICATED_ID, ['access content']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    ParagraphsType::create(['id' => 'vactory_paragraph_multi_template', 'label' => 'Multiple'])->save();
    ParagraphsType::create(['id' => 'vactory_paragraph_tab', 'label' => 'Tab'])->save();
    $this->addField('paragraph', 'vactory_paragraph_multi_template', 'field_vactory_title', 'string');
    $this->addField('paragraph', 'vactory_paragraph_tab', 'field_vactory_title', 'string');
    $this->addField('paragraph', 'vactory_paragraph_multi_template', 'field_vactory_paragraph_tab', 'entity_reference_revisions', -1);
    $this->addField('node', 'article', 'field_vactory_paragraphs', 'entity_reference_revisions', -1);

    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
    [$this->otherNode, $this->otherParagraph, $this->otherTab] = $this->createNodeWithParagraphs(1, 'Other');
  }

  /**
   * An editor updates the paragraph and tab of an own node.
   */
  public function testEditorUpdatesOwnParagraphs(): void {
    $account = $this->logIn(['access dashboard', 'edit own article content']);
    [$node, $paragraph, $tab] = $this->createNodeWithParagraphs((int) $account->id(), 'Own');

    $response = $this->send('POST', "/api/vactory-dashboard/article/node/edit/{$node->id()}/save", $this->edit($paragraph->id(), $tab->id()), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Changed', $this->paragraph($paragraph->id())->get('field_vactory_title')->value);
    $this->assertSame('Changed tab', $this->paragraph($tab->id())->get('field_vactory_title')->value);
    $this->assertSame([(string) $paragraph->id()], $this->paragraphIds((int) $node->id()));
  }

  /**
   * The paragraph and tab of another node sent with an edit are kept as is.
   */
  public function testParagraphsOfAnotherNodeAreKept(): void {
    $account = $this->logIn(['access dashboard', 'edit own article content']);
    [$node] = $this->createNodeWithParagraphs((int) $account->id(), 'Own');

    $response = $this->send('POST', "/api/vactory-dashboard/article/node/edit/{$node->id()}/save", $this->edit($this->otherParagraph->id(), $this->otherTab->id()), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertOtherParagraphsUnchanged();
    // The node gets a new paragraph with the content sent.
    $ids = $this->paragraphIds((int) $node->id());
    $this->assertCount(1, $ids);
    $this->assertNotContains((string) $this->otherParagraph->id(), $ids);
    $this->assertSame('Changed', $this->paragraph(reset($ids))->get('field_vactory_title')->value);
  }

  /**
   * A tab of another node sent with a new node is kept as is.
   */
  public function testTabOfAnotherNodeIsKeptOnCreation(): void {
    $this->logIn(['access dashboard', 'create article content']);
    $body = [
      'bundle' => 'article',
      'language' => 'en',
      'status' => TRUE,
      'fields' => ['title' => 'New'],
      'blocks' => $this->edit(NULL, $this->otherTab->id())['blocks'],
    ];

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/save', $body, $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertOtherParagraphsUnchanged();
  }

  /**
   * Checks that the paragraphs of the other node did not change.
   */
  protected function assertOtherParagraphsUnchanged(): void {
    $paragraph = $this->paragraph($this->otherParagraph->id());
    $tab = $this->paragraph($this->otherTab->id());
    $this->assertSame('Other', $paragraph->get('field_vactory_title')->value);
    $this->assertSame((string) $this->otherNode->id(), (string) $paragraph->get('parent_id')->value);
    $this->assertSame('Other tab', $tab->get('field_vactory_title')->value);
    $this->assertSame((string) $this->otherParagraph->id(), (string) $tab->get('parent_id')->value);
    $this->assertSame([(string) $this->otherParagraph->id()], $this->paragraphIds((int) $this->otherNode->id()));
  }

  /**
   * The body of an edit with one multiple paragraph and one tab.
   */
  protected function edit($paragraph_id, $tab_id): array {
    $block = [
      'bundle' => 'vactory_paragraph_multi_template',
      'title' => 'Changed',
      'show_title' => 1,
      'show_in_anchor_menu' => 0,
      'display' => NULL,
      'introduction' => NULL,
      'items' => [['id' => $tab_id, 'title' => 'Changed tab']],
    ];
    if ($paragraph_id !== NULL) {
      $block['id'] = $paragraph_id;
    }
    return [
      'language' => 'en',
      'has_translation' => TRUE,
      'status' => TRUE,
      'fields' => ['title' => 'Changed node'],
      'blocks' => [$block],
    ];
  }

  /**
   * Creates an article with a multiple paragraph and its tab.
   *
   * @return array
   *   The node, the paragraph and the tab.
   */
  protected function createNodeWithParagraphs(int $uid, string $title): array {
    $tab = Paragraph::create(['type' => 'vactory_paragraph_tab', 'field_vactory_title' => "$title tab"]);
    $tab->save();
    $paragraph = Paragraph::create([
      'type' => 'vactory_paragraph_multi_template',
      'field_vactory_title' => $title,
      'field_vactory_paragraph_tab' => [$tab],
    ]);
    $paragraph->save();
    $node = Node::create([
      'type' => 'article',
      'title' => $title,
      'uid' => $uid,
      'field_vactory_paragraphs' => [$paragraph],
    ]);
    $node->save();
    return [$node, $paragraph, $tab];
  }

  /**
   * Adds a field to a bundle.
   */
  protected function addField(string $entity_type, string $bundle, string $name, string $type, int $cardinality = 1): void {
    if (!FieldStorageConfig::loadByName($entity_type, $name)) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => $entity_type,
        'type' => $type,
        'cardinality' => $cardinality,
        'settings' => $type === 'entity_reference_revisions' ? ['target_type' => 'paragraph'] : [],
      ])->save();
    }
    FieldConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'bundle' => $bundle])->save();
  }

  /**
   * Loads the latest revision of a paragraph.
   */
  protected function paragraph($id): ParagraphInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $storage->resetCache();
    return $storage->loadRevision($storage->getLatestRevisionId($id));
  }

  /**
   * The paragraph ids of the latest revision of a node.
   */
  protected function paragraphIds(int $nid): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $node = $storage->loadRevision($storage->getLatestRevisionId($nid));
    return array_map('strval', array_column($node->get('field_vactory_paragraphs')->getValue(), 'target_id'));
  }

}
