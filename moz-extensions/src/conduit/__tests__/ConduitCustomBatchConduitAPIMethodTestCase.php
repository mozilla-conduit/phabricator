<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class ConduitCustomBatchConduitAPIMethodTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  private function callBatch(PhabricatorUser $viewer, $calls) {
    return id(new ConduitCall('conduit.custom.batch', array('calls' => $calls)))
      ->setUser($viewer)
      ->execute();
  }

  private function callInvalidBatch(PhabricatorUser $viewer, $calls) {
    try {
      $this->callBatch($viewer, $calls);
    } catch (ConduitException $ex) {
      return $ex->getMessage();
    }
    return null;
  }

  private function newCreateDiffCall() {
    $change = array(
      'metadata' => array(),
      'oldPath' => null,
      'currentPath' => 'file',
      'awayPaths' => array(),
      'oldProperties' => array(),
      'newProperties' => array(),
      'type' => ArcanistDiffChangeType::TYPE_ADD,
      'fileType' => ArcanistDiffChangeType::FILE_TEXT,
      'commitHash' => null,
      'hunks' => array(),
    );

    return array(
      'method' => 'differential.creatediff',
      'params' => array('changes' => array($change), 'sourcePath' => '/'),
    );
  }

  private function newRevisionEditCall($diff_phid, array $parent_phids) {
    return array(
      'method' => 'differential.revision.edit',
      'params' => array(
        'transactions' => array(
          array('type' => 'update', 'value' => $diff_phid),
          array('type' => 'title', 'value' => pht('A revision')),
          array('type' => 'testPlan', 'value' => pht('None')),
          array('type' => 'parents.set', 'value' => $parent_phids),
        ),
      ),
    );
  }

  private function newEditCall($revision_phid, $type, $value) {
    return array(
      'method' => 'differential.revision.edit',
      'params' => array(
        'objectIdentifier' => $revision_phid,
        'transactions' => array(array('type' => $type, 'value' => $value)),
      ),
    );
  }

  private function newSetDiffPropertyCall($diff_id, $name) {
    return array(
      'method' => 'differential.setdiffproperty',
      'params' => array(
        'diff_id' => $diff_id,
        'name' => $name,
        'data' => '{"key": "value"}',
      ),
    );
  }

  public function testCallsCreateAStackOfRevisions() {
    $viewer = $this->generateNewTestUser();

    $results = $this->callBatch(
      $viewer,
      array(
        $this->newCreateDiffCall(),
        $this->newRevisionEditCall(
          array('$result' => array(0, 'phid')),
          array()),
        $this->newCreateDiffCall(),
        $this->newRevisionEditCall(
          array('$result' => array(2, 'phid')),
          array(array('$result' => array(1, 'object', 'phid')))),
      ));

    $this->assertEqual(
      array('result'),
      array_keys(last($results)),
      pht('No call should fail: %s', json_encode(last($results))));
    $this->assertEqual(
      4,
      count($results),
      pht('Each call should have a result.'));

    $child = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withPHIDs(array($results[3]['result']['object']['phid']))
      ->executeOne();
    $this->assertEqual(
      $viewer->getPHID(),
      $child->getAuthorPHID(),
      pht('The calls should run as the caller.'));
    $this->assertEqual(
      array($results[1]['result']['object']['phid']),
      PhabricatorEdgeQuery::loadDestinationPHIDs(
        $child->getPHID(),
        DifferentialRevisionDependsOnRevisionEdgeType::EDGECONST),
      pht('The second revision should be stacked on the first one.'));
  }

  public function testCallsStopAtFirstFailure() {
    $viewer = $this->generateNewTestUser();

    $results = $this->callBatch(
      $viewer,
      array(
        $this->newCreateDiffCall(),
        $this->newSetDiffPropertyCall(
          array('$result' => array(0, 'diffid')),
          ''),
        $this->newCreateDiffCall(),
      ));

    $this->assertEqual(
      2,
      count($results),
      pht('The call after the one that failed should not run.'));
    $this->assertTrue(
      (bool)id(new DifferentialDiff())->load($results[0]['result']['diffid']),
      pht('The call before the one that failed should not be undone.'));
    $this->assertEqual(
      array(
        'errorCode' => 'ERR_NO_NAME',
        'errorInfo' => pht('Name cannot be empty.'),
      ),
      $results[1],
      pht('A call should fail like a request for its method does.'));

    $logs = array();
    $table = new PhabricatorConduitMethodCallLog();
    foreach (msort($table->loadAll(), 'getID') as $log) {
      $logs[] = array(
        $log->getCallerPHID(),
        $log->getMethod(),
        $log->getError(),
      );
    }
    $this->assertEqual(
      array(
        array($viewer->getPHID(), 'differential.creatediff', ''),
        array(
          $viewer->getPHID(),
          'differential.setdiffproperty',
          'ERR_NO_NAME',
        ),
      ),
      $logs,
      pht('Each call that ran should be logged with its error.'));
  }

  public function testCallsKeepResultsBeforeAnError() {
    $viewer = $this->generateNewTestUser();

    // Data that is not a string throws a `TypeError`.
    $set_property = $this->newSetDiffPropertyCall(
      array('$result' => array(0, 'diffid')),
      'local:commits');
    $set_property['params']['data'] = array('key' => 'value');

    $results = $this->callBatch(
      $viewer,
      array($this->newCreateDiffCall(), $set_property));

    $this->assertEqual(
      array(array('result'), array('errorCode', 'errorInfo')),
      array_map('array_keys', $results),
      pht('The result of the call before the error should be returned.'));
    $this->assertEqual(
      'ERR-CONDUIT-CORE',
      $results[1]['errorCode'],
      pht('An error should fail its call.'));
  }

  public function testCallsCheckAccessOfCaller() {
    $author = $this->generateNewTestUser();
    $other = $this->generateNewTestUser();

    $created = $this->callBatch(
      $author,
      array(
        $this->newCreateDiffCall(),
        $this->newRevisionEditCall(
          array('$result' => array(0, 'phid')),
          array()),
        $this->newCreateDiffCall(),
      ));
    $revision_phid = $created[1]['result']['object']['phid'];
    $diff_id = $created[2]['result']['diffid'];

    $hide = $this->newEditCall(
      $revision_phid,
      'view',
      PhabricatorPolicies::POLICY_NOONE);
    $this->callBatch($author, array($hide));

    $results = $this->callBatch(
      $other,
      array($this->newSetDiffPropertyCall($diff_id, 'local:commits')));
    // The caller cannot see the diff, which fails the query for it.
    $this->assertEqual(
      'ERR-CONDUIT-CORE',
      $results[0]['errorCode'],
      pht(
        'A property of the diff of another user should not be set: %s',
        json_encode($results[0])));
    $this->assertEqual(
      null,
      id(new DifferentialDiffProperty())->loadOneWhere(
        'diffID = %d',
        $diff_id),
      pht('A call that fails should not set the property.'));

    $results = $this->callBatch(
      $other,
      array($this->newEditCall($revision_phid, 'title', pht('Changed'))));
    $this->assertEqual(
      array('errorCode', 'errorInfo'),
      array_keys($results[0]),
      pht('A revision that the caller cannot see should not be edited.'));
    $this->assertEqual(
      pht('A revision'),
      id(new DifferentialRevisionQuery())
        ->setViewer($author)
        ->withPHIDs(array($revision_phid))
        ->executeOne()
        ->getTitle(),
      pht('A call that fails should not change the revision.'));
  }

  public function testCallsClearRequestCache() {
    // Each Conduit call caches a value as it starts, the request for the
    // batch included.
    $seen = array();
    $listening = true;
    PhutilServiceProfiler::getInstance()->addListener(
      function ($event, $id, array $data) use (&$seen, &$listening) {
        if (!$listening || $event != 'begin' || $data['type'] != 'conduit') {
          return;
        }
        $cache = PhabricatorCaches::getRequestCache();
        $seen[] = $cache->getKey('batch');
        $cache->setKey('batch', true);
      });

    $this->callBatch(
      $this->generateNewTestUser(),
      array($this->newCreateDiffCall(), $this->newCreateDiffCall()));
    $listening = false;

    $this->assertEqual(
      array(null, null, null),
      $seen,
      pht('A call should not see what was cached before it.'));
  }

  public function testCallsFailWithConduitErrorCodes() {
    $viewer = $this->generateNewTestUser();

    $calls = array(
      'ERR-CONDUIT-CALL' => array(
        'method' => 'differential.creatediff',
        'params' => array('unknown' => 1),
      ),
      'ERR-CONDUIT-CORE' => array(
        'method' => 'differential.revision.edit',
        'params' => array(
          'transactions' => array(array('type' => 'unknown', 'value' => 1)),
        ),
      ),
    );
    foreach ($calls as $code => $call) {
      $results = $this->callBatch($viewer, array($call));
      $this->assertEqual(
        $code,
        $results[0]['errorCode'],
        pht('The call should fail with %s.', $code));
      $this->assertTrue(
        phutil_nonempty_string($results[0]['errorInfo']),
        pht('The call that fails with %s should say why.', $code));
    }
  }

  public function testInvalidResultReferenceFails() {
    $viewer = $this->generateNewTestUser();

    $results = $this->callBatch(
      $viewer,
      array(
        $this->newCreateDiffCall(),
        $this->newSetDiffPropertyCall(
          array('$result' => array(1, 'diffid')),
          'local:commits'),
      ));

    $this->assertEqual(
      'ERR-INVALID-PARAMETER',
      $results[1]['errorCode'],
      pht('A call can only refer to the result of an earlier call.'));
  }

  public function testReplaceResults() {
    $results = array(
      array('result' => array('phid' => 'PHID-DIFF-1', 'none' => null)),
      array('result' => array('object' => array('phid' => 'PHID-DREV-1'))),
    );

    $this->assertEqual(
      array(
        'plain' => array('$result' => array(0, 'phid'), 'other' => 1),
        'nested' => array(array('value' => array('PHID-DREV-1'))),
        'top' => 'PHID-DIFF-1',
        'none' => null,
      ),
      ConduitCustomBatchConduitAPIMethod::replaceResults(
        array(
          'plain' => array('$result' => array(0, 'phid'), 'other' => 1),
          'nested' => array(
            array(
              'value' => array(
                array('$result' => array(1, 'object', 'phid')),
              ),
            ),
          ),
          'top' => array('$result' => array(0, 'phid')),
          'none' => array('$result' => array(0, 'none')),
        ),
        $results),
      pht('Only a map with nothing but "$result" should be replaced.'));

    $invalid_paths = array(
      'no keys' => array(),
      'a string' => 'phid',
      'a map' => array('index' => 0, 'key' => 'phid'),
      'a missing key' => array(0, 'id'),
      'a key that is a list' => array(0, array('phid')),
      'a key of a value that is not a map' => array(0, 'phid', 'more'),
    );
    foreach ($invalid_paths as $name => $path) {
      $caught = null;
      try {
        ConduitCustomBatchConduitAPIMethod::replaceResults(
          array('value' => array('$result' => $path)),
          $results);
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertEqual(
        'ERR-INVALID-PARAMETER',
        $caught ? $caught->getMessage() : null,
        pht('A path with %s should be rejected.', $name));
    }
  }

  public function testInvalidCallsAreRejected() {
    $viewer = $this->generateNewTestUser();

    $invalid_calls = array(
      'a string for the calls' => 'calls',
      'a map of calls' => array('first' => $this->newCreateDiffCall()),
      'a string for a call' => array('call'),
      'a key that a call does not have' => array(
        $this->newCreateDiffCall() + array('other' => 1),
      ),
      'a method that is not listed' => array(
        array('method' => 'conduit.ping', 'params' => array('a' => 1)),
      ),
      'a method that is not a string' => array(
        array('method' => true, 'params' => array('a' => 1)),
      ),
      'no parameters' => array(
        array('method' => 'differential.creatediff'),
      ),
      'parameters that are a list' => array(
        array('method' => 'differential.creatediff', 'params' => array(1)),
      ),
      'more calls than the limit' => array_fill(
        0,
        ConduitCustomBatchConduitAPIMethod::MAX_CALLS + 1,
        $this->newCreateDiffCall()),
    );
    foreach ($invalid_calls as $name => $calls) {
      $this->assertEqual(
        'ERR-INVALID-PARAMETER',
        $this->callInvalidBatch($viewer, $calls),
        pht('Calls with %s should be rejected.', $name));
    }

    $results = $this->callBatch(
      $viewer,
      array_fill(
        0,
        ConduitCustomBatchConduitAPIMethod::MAX_CALLS,
        $this->newSetDiffPropertyCall(1, '')));
    $this->assertEqual(
      array('ERR_NO_NAME'),
      ipull($results, 'errorCode'),
      pht('As many calls as the limit should be accepted.'));
  }

  public function testCallsKeepResultsWhenLoggingFails() {
    $viewer = $this->generateNewTestUser();

    $conn = id(new PhabricatorConduitMethodCallLog())->establishConnection('w');
    $get_depth = Closure::bind(
      function () {
        return $this->getTransactionState()->getDepth();
      },
      $conn,
      'AphrontDatabaseConnection');
    $depth = $get_depth();

    // 1213 is a deadlock. It is simulated when the first log is written.
    $failed = false;
    PhutilServiceProfiler::getInstance()->addListener(
      function ($event, $id, array $data) use ($conn, &$failed) {
        $query = (string)idx($data, 'query');
        if ($failed || $event != 'begin' || strncmp($query, 'INSERT', 6)) {
          return;
        }
        if (strpos($query, 'conduit_methodcalllog') !== false) {
          $conn->simulateErrorOnNextQuery(1213);
          $failed = true;
        }
      });

    $results = $this->callBatch($viewer, array($this->newCreateDiffCall()));

    $this->assertTrue($failed, pht('Writing the log should have failed.'));
    $this->assertEqual(
      array(array('result')),
      array_map('array_keys', $results),
      pht('The results should be returned when the calls cannot be logged.'));
    $this->assertEqual(
      $depth,
      $get_depth(),
      pht('A log that cannot be written should not leave a transaction.'));
  }

  public function testNoCallsGiveNoResults() {
    $this->assertEqual(
      array(),
      $this->callBatch($this->generateNewTestUser(), array()),
      pht('An empty list of calls should give an empty list of results.'));
  }

}
