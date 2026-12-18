<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class ConduitCustomBatchConduitAPIMethod extends ConduitAPIMethod {

  const MAX_CALLS = 100;
  const METHODS = array(
    'differential.creatediff',
    'differential.revision.edit',
    'differential.setdiffproperty',
  );

  public function getAPIMethodName() {
    return 'conduit.custom.batch';
  }

  public function getMethodDescription() {
    return pht(
      'Run several of the Conduit API methods %s in one request, in order, '.
      'as the caller. Each call is a map with a "method" and its "params". '.
      'A parameter value of the form {"$result": [0, "object", "phid"]} is '.
      'replaced by that value from the result of an earlier call. The '.
      'calls stop at the first one that fails, and the calls before it are '.
      'not undone. Returns a list with a "result", or an "errorCode" and '.
      '"errorInfo", for each call that ran.',
      implode(', ', self::METHODS));
  }

  public function getMethodStatus() {
    return self::METHOD_STATUS_UNSTABLE;
  }

  protected function defineParamTypes() {
    return array(
      'calls' => 'required list<map<string, wild>>',
    );
  }

  protected function defineReturnType() {
    return 'list<map<string, wild>>';
  }

  protected function defineErrorTypes() {
    return array(
      'ERR-INVALID-PARAMETER' => pht(
        'The calls are not a list of at most %d maps, each with one of the '.
        'methods that can be run and a map of "params".',
        self::MAX_CALLS),
    );
  }

  protected function execute(ConduitAPIRequest $request) {
    $calls = $request->getValue('calls');
    if (!is_array($calls) ||
        !phutil_is_natural_list($calls) ||
        count($calls) > self::MAX_CALLS) {
      throw new ConduitException('ERR-INVALID-PARAMETER');
    }

    foreach ($calls as $call) {
      if (!is_array($call) ||
          count($call) !== 2 ||
          !in_array(idx($call, 'method'), self::METHODS, true) ||
          !is_array(idx($call, 'params')) ||
          phutil_is_natural_list($call['params'])) {
        throw new ConduitException('ERR-INVALID-PARAMETER');
      }
    }

    $viewer = $request->getUser();

    $results = array();
    $logs = array();
    foreach ($calls as $call) {
      $conduit_call = null;
      $time_start = microtime(true);
      try {
        // What the previous call cached for the request, like the Spaces the
        // caller can see, may no longer hold.
        PhabricatorCaches::destroyRequestCache();

        $params = self::replaceResults($call['params'], $results);
        $conduit_call = id(new ConduitCall($call['method'], $params))
          ->setUser($viewer);
        $result = array('result' => $conduit_call->execute());
      } catch (Throwable $ex) {
        // An `Error` is caught too, as the caller needs the results of the
        // calls that ran before it.
        $result = self::newError($ex, $conduit_call);
      }
      $results[] = $result;

      $logs[] = id(new PhabricatorConduitMethodCallLog())
        ->setCallerPHID($viewer->getPHID())
        ->setMethod($call['method'])
        ->setError((string)idx($result, 'errorCode'))
        ->setDuration(phutil_microseconds_since($time_start));

      if (isset($result['errorCode'])) {
        break;
      }
    }

    self::saveCallLogs($logs);

    return $results;
  }

  /**
   * Log each call like a request for its method alone is logged, as the
   * request is logged as a successful one for this method. The rows are
   * written in one transaction, so that there is one commit to wait for.
   */
  private static function saveCallLogs(array $logs) {
    if (!$logs || PhabricatorEnv::isReadOnly()) {
      return;
    }

    $unguarded = AphrontWriteGuard::beginScopedUnguardedWrites();
    $table = new PhabricatorConduitMethodCallLog();
    try {
      $table->openTransaction();
      try {
        foreach ($logs as $log) {
          $log->save();
        }
      } catch (Throwable $ex) {
        // A lost connection has already ended the transaction.
        if ($table->establishConnection('w')->isInsideTransaction()) {
          $table->killTransaction();
        }
        throw $ex;
      }
      $table->saveTransaction();
    } catch (Throwable $ex) {
      // The calls ran and are not undone, so the caller still needs their
      // results.
      phlog($ex);
    }
    unset($unguarded);
  }

  public static function replaceResults(array $params, array $results) {
    foreach ($params as $name => $value) {
      if (!is_array($value)) {
        continue;
      }

      if (array_keys($value) !== array('$result')) {
        $params[$name] = self::replaceResults($value, $results);
        continue;
      }

      $path = $value['$result'];
      if (!is_array($path) || !$path || !phutil_is_natural_list($path)) {
        throw self::newResultError();
      }

      // The first key of the path is the index of the call.
      $result = ipull($results, 'result');
      foreach ($path as $key) {
        if ((!is_int($key) && !is_string($key)) ||
            !is_array($result) ||
            !array_key_exists($key, $result)) {
          throw self::newResultError();
        }
        $result = $result[$key];
      }
      $params[$name] = $result;
    }

    return $params;
  }

  private static function newResultError() {
    return id(new ConduitException('ERR-INVALID-PARAMETER'))
      ->setErrorDescription(
        pht('A "$result" does not name a value in an earlier result.'));
  }

  private static function newError(Throwable $ex, ?ConduitCall $call) {
    if (!($ex instanceof ConduitException)) {
      phlog($ex);
      return array(
        'errorCode' => 'ERR-CONDUIT-CORE',
        'errorInfo' => $ex->getMessage(),
      );
    }

    // The error code and description that a request for the method alone
    // gives.
    $code = $ex->getMessage();
    $info = $ex->getErrorDescription();
    if (!$info && !$call) {
      // The parameters of the call are not ones that its method takes.
      return array('errorCode' => 'ERR-CONDUIT-CALL', 'errorInfo' => $code);
    }

    return array(
      'errorCode' => $code,
      'errorInfo' => $info ? $info : $call->getErrorDescription($code),
    );
  }

}
