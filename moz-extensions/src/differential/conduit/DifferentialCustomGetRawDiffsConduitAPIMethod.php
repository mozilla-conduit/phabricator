<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialCustomGetRawDiffsConduitAPIMethod
  extends DifferentialConduitAPIMethod {

  public function getAPIMethodName() {
    return 'differential.custom.getrawdiffs';
  }

  public function getMethodDescription() {
    return pht(
      'Retrieve several raw diffs, keyed by diff ID, in the same format as '.
      '"differential.getrawdiff". The raw diffs of a request for more than '.
      'one diff can be %s bytes in total. No diff IDs give an empty list.',
      new PhutilNumber(self::MAX_BYTES));
  }

  public function getMethodStatus() {
    return self::METHOD_STATUS_UNSTABLE;
  }

  protected function defineParamTypes() {
    return array(
      'diffIDs' => 'required list<int>',
    );
  }

  protected function defineReturnType() {
    return 'map<string, string>';
  }

  protected function defineErrorTypes() {
    return array(
      'ERR_NOT_FOUND' => pht('A diff was not found.'),
      'ERR-INVALID-PARAMETER' => pht(
        '"diffIDs" is not a list of at most %d diff IDs.',
        self::MAX_DIFFS),
      'ERR-TOO-LARGE' => pht(
        'The raw diffs are larger than %s bytes in total. A request for one '.
        'diff has no limit.',
        new PhutilNumber(self::MAX_BYTES)),
    );
  }

  const MAX_DIFFS = 100;
  const MAX_BYTES = 128 * 1024 ** 2;

  protected function execute(ConduitAPIRequest $request) {
    $diff_ids = $request->getValue('diffIDs');
    if (!is_array($diff_ids) || !phutil_is_natural_list($diff_ids)) {
      throw self::newInvalidDiffIDsError();
    }

    // A request that is not JSON sends the IDs as strings.
    foreach ($diff_ids as $key => $diff_id) {
      $is_id = is_int($diff_id) ||
        (is_string($diff_id) && ctype_digit($diff_id));
      if (!$is_id || (int)$diff_id < 1) {
        throw self::newInvalidDiffIDsError();
      }
      $diff_ids[$key] = (int)$diff_id;
    }

    $diff_ids = array_unique($diff_ids);
    if (count($diff_ids) > self::MAX_DIFFS) {
      throw id(new ConduitException('ERR-INVALID-PARAMETER'))
        ->setErrorDescription(
          pht('At most %d diffs can be requested at once.', self::MAX_DIFFS));
    }

    // A caller can ask for a diff alone that does not fit with others.
    $byte_limit = (count($diff_ids) > 1) ? self::MAX_BYTES : null;

    return self::loadRawDiffs($request->getUser(), $diff_ids, $byte_limit);
  }

  /**
   * Render the diffs one after another, so that the hunks of one diff are
   * loaded at a time. Without a byte limit, the raw diffs can have any size.
   */
  public static function loadRawDiffs(
    PhabricatorUser $viewer,
    array $diff_ids,
    $byte_limit) {

    $patches = array();
    foreach ($diff_ids as $diff_id) {
      // `executeOne()` throws for a diff that the viewer cannot see.
      $diff = head(id(new DifferentialDiffQuery())
        ->withIDs(array($diff_id))
        ->setViewer($viewer)
        ->needChangesets(true)
        ->execute());
      if (!$diff) {
        throw new ConduitException('ERR_NOT_FOUND');
      }

      $renderer = id(new DifferentialRawDiffRenderer())
        ->setChangesets($diff->getChangesets())
        ->setViewer($viewer)
        ->setFormat('git');

      if ($byte_limit !== null) {
        // The renderer takes a limit of zero as no limit.
        if ($byte_limit < 1) {
          throw new ConduitException('ERR-TOO-LARGE');
        }
        $renderer->setByteLimit($byte_limit);
      }

      try {
        $patch = $renderer->buildPatch();
      } catch (ArcanistDiffByteSizeException $ex) {
        throw new ConduitException('ERR-TOO-LARGE');
      }

      if ($byte_limit !== null) {
        $byte_limit -= strlen($patch);
      }
      $patches[$diff_id] = $patch;
    }

    return $patches;
  }

  private static function newInvalidDiffIDsError() {
    return id(new ConduitException('ERR-INVALID-PARAMETER'))
      ->setErrorDescription(pht('"diffIDs" must be a list of diff IDs.'));
  }

}
