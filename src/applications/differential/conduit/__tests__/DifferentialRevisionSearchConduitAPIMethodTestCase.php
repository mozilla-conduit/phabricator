<?php

final class DifferentialRevisionSearchConduitAPIMethodTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testStackGraphAndDiffID() {
    $author = $this->generateNewTestUser();

    $base = $this->newRevision($author, array());
    $middle = $this->newRevision($author, array($base->getPHID()));
    $top = $this->newRevision($author, array($middle->getPHID()));
    $alone = $this->newRevision($author, array());

    $this->editRevision($author, $base, array(
      array(
        'type' => 'update',
        'value' => $this->newDiff($author)->getPHID(),
      ),
    ));

    $revisions = array($base, $middle, $top, $alone);
    $result = id(new ConduitCall(
      'differential.revision.search',
      array(
        'constraints' => array(
          'phids' => mpull($revisions, 'getPHID'),
        ),
      )))
      ->setUser($author)
      ->execute();
    $data = ipull($result['data'], 'fields', 'phid');

    $stack_edges = array(
      $top->getPHID() => array($middle->getPHID()),
      $middle->getPHID() => array($base->getPHID()),
    );

    foreach ($revisions as $revision) {
      $revision = id(new DifferentialRevisionQuery())
        ->setViewer($author)
        ->withPHIDs(array($revision->getPHID()))
        ->executeOne();
      $fields = $data[$revision->getPHID()];

      $this->assertEqual(
        (int)$revision->loadActiveDiff()->getID(),
        (int)$fields['diffID']);

      $expect = ($revision->getPHID() === $alone->getPHID())
        ? array($alone->getPHID() => array())
        : $stack_edges + array($base->getPHID() => array());
      $this->assertEqual(
        $this->sortEdges($expect),
        $this->sortEdges($fields['stackGraph']));
    }

    $expect = $stack_edges + array($base->getPHID() => array());
    foreach (array($base, $middle, $top) as $revision) {
      PhabricatorCaches::destroyRequestCache();
      $result = $this->search($author, array($revision));
      $this->assertEqual(
        $this->sortEdges($expect),
        $this->sortEdges($result['data'][0]['fields']['stackGraph']),
        pht('A search for one revision should give the graph of its stack.'));
    }
  }

  public function testStackGraphSharedWithStack() {
    $author = $this->generateNewTestUser();

    $base = $this->newRevision($author, array());
    $top = $this->newRevision($author, array($base->getPHID()));

    PhabricatorCaches::destroyRequestCache();
    $this->search($author, array($top));

    $this->assertTrue(
      PhabricatorCaches::getRequestCache()->getKey(
        'differential.stack-graph.'.$base->getPHID()) !== null,
      pht('The graph of a revision should be kept for its whole stack.'));
  }

  public function testStackGraphOutsidePage() {
    $author = $this->generateNewTestUser();

    $left = $this->newRevision($author, array());
    $right = $this->newRevision($author, array());
    $merge = $this->newRevision(
      $author,
      array($left->getPHID(), $right->getPHID()));
    $top = $this->newRevision($author, array($merge->getPHID()));

    $result = $this->search($author, array($top));
    $fields = head($result['data'])['fields'];

    $this->assertEqual(
      $this->sortEdges(
        array(
          $top->getPHID() => array($merge->getPHID()),
          $merge->getPHID() => array($left->getPHID(), $right->getPHID()),
          $left->getPHID() => array(),
          $right->getPHID() => array(),
        )),
      $this->sortEdges($fields['stackGraph']));
  }

  public function testStackGraphEdgeQueriesDoNotGrowWithStack() {
    $author = $this->generateNewTestUser();
    $short = $this->newStack($author, 2);
    $long = $this->newStack($author, 4);
    $this->countSearchQueries($author, $short);

    $this->assertEqual(
      $this->countSearchQueries($author, $short, '`edge`'),
      $this->countSearchQueries($author, $long, '`edge`'));
  }

  public function testWebSearchLoadsNoStackGraphEdges() {
    $author = $this->generateNewTestUser();
    $stack = $this->newStack($author, 2);

    $edge_types = sprintf(
      "'%s', '%s'",
      DifferentialRevisionDependsOnRevisionEdgeType::EDGECONST,
      DifferentialRevisionDependedOnByRevisionEdgeType::EDGECONST);

    $this->assertEqual(
      1,
      $this->countSearchQueries($author, $stack, $edge_types));
    $this->assertEqual(
      0,
      $this->countWebSearchQueries($author, $stack, $edge_types));
  }

  public function testWebSearchLoadsNoDiffIDs() {
    $author = $this->generateNewTestUser();
    $stack = $this->newStack($author, 2);

    $diff_ids = 'SELECT revisionID, id FROM';

    $this->assertEqual(
      1,
      $this->countSearchQueries($author, $stack, $diff_ids));
    $this->assertEqual(
      0,
      $this->countWebSearchQueries($author, $stack, $diff_ids));
  }

  public function testDiffIDWithoutLoadedDiffIDs() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author, array());
    $this->editRevision($author, $revision, array(
      array(
        'type' => 'update',
        'value' => $this->newDiff($author)->getPHID(),
      ),
    ));

    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($author)
      ->withPHIDs(array($revision->getPHID()))
      ->executeOne();
    $fields = $revision->getFieldValuesForConduit();

    $this->assertEqual(
      (int)$revision->loadActiveDiff()->getID(),
      (int)$fields['diffID']);
  }

  public function testSearchQueriesDoNotGrowWithStack() {
    $author = $this->generateNewTestUser();
    $short = $this->newStack($author, 2);
    $long = $this->newStack($author, 4);
    $this->countSearchQueries($author, $short);

    $this->assertEqual(
      $this->countSearchQueries($author, $short),
      $this->countSearchQueries($author, $long));
  }

  private function newStack(PhabricatorUser $author, $size) {
    $stack = array();
    $parents = array();
    for ($ii = 0; $ii < $size; $ii++) {
      $revision = $this->newRevision($author, $parents);
      $stack[] = $revision;
      $parents = array($revision->getPHID());
    }
    return $stack;
  }

  private function countSearchQueries(
    PhabricatorUser $viewer,
    array $revisions,
    $fragment = null) {

    return $this->countQueries(
      function () use ($viewer, $revisions) {
        $this->search($viewer, $revisions);
      },
      $fragment);
  }

  private function countWebSearchQueries(
    PhabricatorUser $viewer,
    array $revisions,
    $fragment) {

    $engine = id(new DifferentialRevisionSearchEngine())
      ->setViewer($viewer);
    $query = $engine->buildQueryFromSavedQuery(
      $engine->buildSavedQueryFromBuiltin('all'));
    $query->setViewer($viewer);

    $found = array();
    $queries = $this->countQueries(
      function () use ($query, &$found) {
        $found = $query->execute();
      },
      $fragment);
    $this->assertEqual(count($revisions), count($found));

    return $queries;
  }

  private function countQueries($run, $fragment) {
    PhabricatorCaches::destroyRequestCache();
    $counter = new ArrayObject(array('counting' => true, 'queries' => 0));
    PhutilServiceProfiler::getInstance()->addListener(
      function ($event, $id, $data) use ($counter, $fragment) {
        if ($counter['counting'] && $event === 'begin' &&
            idx($data, 'type') === 'query' &&
            ($fragment === null ||
              strpos(idx($data, 'query', ''), $fragment) !== false)) {
          $counter['queries']++;
        }
      });

    $run();
    $counter['counting'] = false;

    return $counter['queries'];
  }

  private function search(PhabricatorUser $viewer, array $revisions) {
    return id(new ConduitCall(
      'differential.revision.search',
      array(
        'constraints' => array(
          'phids' => mpull($revisions, 'getPHID'),
        ),
      )))
      ->setUser($viewer)
      ->execute();
  }

  private function sortEdges(array $edges) {
    ksort($edges);
    foreach ($edges as $phid => $parents) {
      sort($parents);
      $edges[$phid] = $parents;
    }
    return $edges;
  }

  private function newRevision(PhabricatorUser $author, array $parents) {
    $xactions = array(
      array(
        'type' => 'update',
        'value' => $this->newDiff($author)->getPHID(),
      ),
      array(
        'type' => 'title',
        'value' => pht('Fruit'),
      ),
      array(
        'type' => 'testPlan',
        'value' => pht('Ate it.'),
      ),
    );
    if ($parents) {
      $xactions[] = array(
        'type' => 'parents.set',
        'value' => $parents,
      );
    }

    $result = id(new ConduitCall(
      'differential.revision.edit',
      array(
        'transactions' => $xactions,
      )))
      ->setUser($author)
      ->execute();

    return id(new DifferentialRevisionQuery())
      ->setViewer($author)
      ->withPHIDs(array($result['object']['phid']))
      ->executeOne();
  }

  private function newDiff(PhabricatorUser $author) {
    $raw_diff = <<<EODIFF
diff --git a/fruit b/fruit
new file mode 100644
index 0000000..1c0f49d
--- /dev/null
+++ b/fruit
@@ -0,0 +1 @@
+apple
EODIFF;

    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);

    return DifferentialDiff::newFromRawChanges($author, $changes)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();
  }

  private function editRevision(
    PhabricatorUser $actor,
    DifferentialRevision $revision,
    array $xactions) {

    return id(new ConduitCall(
      'differential.revision.edit',
      array(
        'objectIdentifier' => $revision->getPHID(),
        'transactions' => $xactions,
      )))
      ->setUser($actor)
      ->execute();
  }

}
