<?php

final class AphrontDatabaseConnectionCommitTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testCommitFailures() {
    // A commit is only sent outside the transaction that a test runs in.
    LiskDAO::endIsolateAllLiskEffectsToTransactions();
    try {
      $conn = id(new HarbormasterScratchTable())->establishConnection('w');

      foreach ($this->getCommitErrors() as $error => $class) {
        $conn->openTransaction();
        $conn->simulateErrorOnNextQuery($error);

        $caught = null;
        try {
          $conn->saveTransaction();
        } catch (AphrontQueryException $ex) {
          $caught = $ex;
        }

        $this->assertEqual(
          $class,
          $caught ? get_class($caught) : null,
          pht('A commit that fails with error %d should throw.', $error));
        $this->assertFalse(
          $conn->isInsideTransaction(),
          pht(
            'A commit that fails with error %d should end the transaction.',
            $error));
      }

      $this->assertExceptionMessage(
        'Exception',
        'Too many calls',
        function () use ($conn) {
          $conn->saveTransaction();
        });
    } finally {
      LiskDAO::beginIsolateAllLiskEffectsToTransactions();
    }
  }

  public function testEdgeEditorCommitFailures() {
    $type = PhabricatorTestNoCycleEdgeType::EDGECONST;

    // A commit is only sent outside the transaction that a test runs in.
    LiskDAO::endIsolateAllLiskEffectsToTransactions();
    try {
      $src = id(new HarbormasterObject())->save();
      $dst = id(new HarbormasterObject())->save();
      $conn = $src->establishConnection('w');

      foreach ($this->getCommitErrors() as $error => $class) {
        $this->simulateErrorOnQuery($conn, self::COMMIT, $error);

        $caught = null;
        try {
          id(new PhabricatorEdgeEditor())
            ->addEdge($src->getPHID(), $type, $dst->getPHID())
            ->save();
        } catch (AphrontQueryException $ex) {
          $caught = $ex;
        }

        $this->assertEqual(
          $class,
          $caught ? get_class($caught) : null,
          pht(
            'An edge edit whose commit fails with error %d should throw '.
            'that failure.',
            $error));
        $this->assertFalse(
          PhabricatorGlobalLock::newLock('edge.cycle:'.$type)->isLocked(),
          pht(
            'An edge edit whose commit fails with error %d should release '.
            'the cycle lock.',
            $error));

        // A simulated error still sends the commit.
        id(new PhabricatorEdgeEditor())
          ->removeEdge($src->getPHID(), $type, $dst->getPHID())
          ->save();
      }

      $src->delete();
      $dst->delete();
    } finally {
      LiskDAO::beginIsolateAllLiskEffectsToTransactions();
    }
  }

  public function testTransactionEditorCommitFailures() {
    $actor = PhabricatorUser::getOmnipotentUser();
    $acting_as = id(new PhabricatorDashboardApplication())->getPHID();
    $type_name = PhabricatorDashboardPanelNameTransaction::TRANSACTIONTYPE;

    // A commit is only sent outside the transaction that a test runs in.
    LiskDAO::endIsolateAllLiskEffectsToTransactions();
    try {
      foreach ($this->getCommitErrors() as $error => $class) {
        $panel = PhabricatorDashboardPanel::initializeNewPanel($actor)
          ->setPanelType('text')
          ->setAuthorPHID($acting_as)
          ->setEditPolicy(PhabricatorPolicies::POLICY_ADMIN);

        $xactions = array();
        $xactions[] = id(new PhabricatorDashboardPanelTransaction())
          ->setTransactionType($type_name)
          ->setNewValue(pht('Panel %d', $error));

        $editor = id(new PhabricatorDashboardPanelTransactionEditor())
          ->setActor($actor)
          ->setActingAsPHID($acting_as)
          ->setContentSource($this->newContentSource())
          ->setContinueOnNoEffect(true);

        $conn = $panel->establishConnection('w');
        $this->simulateErrorOnQuery($conn, self::COMMIT, $error);

        $caught = null;
        try {
          $editor->applyTransactions($panel, $xactions);
        } catch (AphrontQueryException $ex) {
          $caught = $ex;
        }

        $this->assertEqual(
          $class,
          $caught ? get_class($caught) : null,
          pht(
            'An edit whose commit fails with error %d should throw that '.
            'failure.',
            $error));

        // A simulated error still sends the commit.
        id(new PhabricatorDestructionEngine())->destroyObject($panel);
      }
    } finally {
      LiskDAO::beginIsolateAllLiskEffectsToTransactions();
    }
  }

  public function testEdgeEditorLostConnection() {
    $type = PhabricatorTestNoCycleEdgeType::EDGECONST;

    // A lost connection ends every transaction, the one that a test runs in
    // included.
    LiskDAO::endIsolateAllLiskEffectsToTransactions();
    try {
      $src = id(new HarbormasterObject())->save();
      $dst = id(new HarbormasterObject())->save();
      $conn = $src->establishConnection('w');

      // 2006 is a lost connection.
      $this->simulateErrorOnQuery($conn, '/^INSERT INTO \S*edge\b/', 2006);

      $caught = null;
      try {
        id(new PhabricatorEdgeEditor())
          ->addEdge($src->getPHID(), $type, $dst->getPHID())
          ->save();
      } catch (AphrontQueryException $ex) {
        $caught = $ex;
      }

      $this->assertEqual(
        'AphrontConnectionLostQueryException',
        $caught ? get_class($caught) : null,
        pht('An edge edit that loses its connection should throw that.'));
      $this->assertFalse(
        PhabricatorGlobalLock::newLock('edge.cycle:'.$type)->isLocked(),
        pht(
          'An edge edit that loses its connection should release the cycle '.
          'lock.'));

      $src->delete();
      $dst->delete();
    } finally {
      LiskDAO::beginIsolateAllLiskEffectsToTransactions();
    }
  }

  public function testTransactionEditorLostConnection() {
    $actor = PhabricatorUser::getOmnipotentUser();
    $acting_as = id(new PhabricatorDashboardApplication())->getPHID();
    $type_name = PhabricatorDashboardPanelNameTransaction::TRANSACTIONTYPE;

    // A lost connection ends every transaction, the one that a test runs in
    // included.
    LiskDAO::endIsolateAllLiskEffectsToTransactions();
    try {
      $panel = PhabricatorDashboardPanel::initializeNewPanel($actor)
        ->setPanelType('text')
        ->setAuthorPHID($acting_as)
        ->setEditPolicy(PhabricatorPolicies::POLICY_ADMIN);

      $xactions = array();
      $xactions[] = id(new PhabricatorDashboardPanelTransaction())
        ->setTransactionType($type_name)
        ->setNewValue(pht('Panel'));

      $editor = id(new PhabricatorDashboardPanelTransactionEditor())
        ->setActor($actor)
        ->setActingAsPHID($acting_as)
        ->setContentSource($this->newContentSource())
        ->setContinueOnNoEffect(true);

      // 2006 is a lost connection.
      $this->simulateErrorOnQuery(
        $panel->establishConnection('w'),
        '/^INSERT INTO \S*dashboard_panel\b/',
        2006);

      $caught = null;
      try {
        $editor->applyTransactions($panel, $xactions);
      } catch (AphrontQueryException $ex) {
        $caught = $ex;
      }

      $this->assertEqual(
        'AphrontConnectionLostQueryException',
        $caught ? get_class($caught) : null,
        pht('An edit that loses its connection should throw that.'));
    } finally {
      LiskDAO::beginIsolateAllLiskEffectsToTransactions();
    }
  }

  const COMMIT = '/^COMMIT$/';

  private function getCommitErrors() {
    // 2006 is a lost connection and 1213 is a deadlock.
    return array(
      2006 => 'AphrontConnectionLostQueryException',
      1213 => 'AphrontDeadlockQueryException',
    );
  }

  /**
   * Simulates an error on the next query that matches a pattern, which an
   * editor sends after other queries.
   */
  private function simulateErrorOnQuery(
    AphrontDatabaseConnection $conn,
    $pattern,
    $error) {

    PhutilServiceProfiler::getInstance()->addListener(
      function ($event, $id, array $data) use ($conn, $pattern, &$error) {
        if (!$error || $event != 'begin') {
          return;
        }
        if (preg_match($pattern, (string)idx($data, 'query'))) {
          $conn->simulateErrorOnNextQuery($error);
          $error = null;
        }
      });
  }

}
