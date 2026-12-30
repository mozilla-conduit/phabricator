<?php

final class PhabricatorWorkerActiveTaskTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  private function countTaskData() {
    return count(id(new PhabricatorWorkerTaskData())->loadAll());
  }

  public function testFailedSaveOfNewTaskRollsBackItsData() {
    $data_count = $this->countTaskData();

    // The class name does not fit its column, so the task fails to save once
    // its data is saved.
    $task = id(new PhabricatorWorkerActiveTask())
      ->setTaskClass(str_repeat('x', 128))
      ->setPriority(PhabricatorWorker::PRIORITY_DEFAULT)
      ->setData(array('key' => 'value'));

    $caught = null;
    try {
      $task->forceSaveWithoutLease();
    } catch (AphrontQueryException $ex) {
      $caught = $ex;
    }

    $this->assertTrue(
      $caught && strpos($caught->getMessage(), 'taskClass') !== false,
      pht('A task whose class name is too long should fail to save.'));
    $this->assertEqual(
      $data_count,
      $this->countTaskData(),
      pht('The data of a task that failed to save should not be kept.'));
  }

  public function testLostConnectionOfNewTaskIsReported() {
    $conn = id(new PhabricatorWorkerActiveTask())->establishConnection('w');

    // The connection is lost on the write of the data, which is the first
    // query inside the transaction.
    $data = new PhabricatorWorkerLostConnectionTestData($conn);

    $task = id(new PhabricatorWorkerActiveTask())
      ->setTaskClass('PhabricatorTestWorker')
      ->setPriority(PhabricatorWorker::PRIORITY_DEFAULT)
      ->setData($data);

    $caught = null;
    try {
      $task->forceSaveWithoutLease();
    } catch (Throwable $ex) {
      $caught = $ex;
    }

    // The lost connection also ended the transaction that the test runs in,
    // which the test harness rolls back after the test.
    $conn->openTransaction();

    $this->assertEqual(
      'AphrontConnectionLostQueryException',
      $caught ? get_class($caught) : null,
      pht('A task that loses its connection should report that.'));
  }

}
