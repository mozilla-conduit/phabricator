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
      '"differential.getrawdiff".');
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
        'More than %d diffs were requested.',
        self::MAX_DIFFS),
    );
  }

  const MAX_DIFFS = 100;
  const DIFFS_PER_QUERY = 10;

  protected function execute(ConduitAPIRequest $request) {
    $diff_ids = array_unique($request->getValue('diffIDs'));
    if (!$diff_ids) {
      return array();
    }

    if (count($diff_ids) > self::MAX_DIFFS) {
      throw id(new ConduitException('ERR-INVALID-PARAMETER'))
        ->setErrorDescription(
          pht('At most %d diffs can be requested at once.', self::MAX_DIFFS));
    }

    $viewer = $request->getUser();

    $patches = array();
    foreach (array_chunk($diff_ids, self::DIFFS_PER_QUERY) as $chunk) {
      $diffs = id(new DifferentialDiffQuery())
        ->withIDs($chunk)
        ->setViewer($viewer)
        ->needChangesets(true)
        ->execute();
      $diffs = mpull($diffs, null, 'getID');

      foreach ($chunk as $diff_id) {
        $diff = idx($diffs, $diff_id);
        if (!$diff) {
          throw new ConduitException('ERR_NOT_FOUND');
        }

        $patches[$diff_id] = id(new DifferentialRawDiffRenderer())
          ->setChangesets($diff->getChangesets())
          ->setViewer($viewer)
          ->setFormat('git')
          ->buildPatch();
      }
    }

    return $patches;
  }

}
