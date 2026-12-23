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

      // 2006 is a lost connection and 1213 is a deadlock.
      $errors = array(
        2006 => 'AphrontConnectionLostQueryException',
        1213 => 'AphrontDeadlockQueryException',
      );
      foreach ($errors as $error => $class) {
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
    } finally {
      LiskDAO::beginIsolateAllLiskEffectsToTransactions();
    }
  }

}
