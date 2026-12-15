<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialCustomRevisionUnresolvedInlinesConduitAPIMethod
  extends DifferentialConduitAPIMethod {

  public function getAPIMethodName() {
    return 'differential.custom.revision.unresolved-inlines';
  }

  public function getMethodDescription() {
    return pht(
      'Return the PHIDs of the given revisions which have published inline '.
      'comments that are not marked done. A comment is done in the same '.
      'cases as the "isDone" field of its transaction in '.
      '"transaction.search".');
  }

  public function getMethodStatus() {
    return self::METHOD_STATUS_UNSTABLE;
  }

  protected function defineParamTypes() {
    return array(
      'revisionPHIDs' => 'required list<phid>',
    );
  }

  protected function defineReturnType() {
    return 'list<phid>';
  }

  protected function defineErrorTypes() {
    return array(
      'ERR-INVALID-PARAMETER' => pht(
        'More than %d revisions were requested.',
        self::MAX_REVISIONS),
    );
  }

  const MAX_REVISIONS = 1000;

  protected function execute(ConduitAPIRequest $request) {
    $viewer = $request->getUser();

    $revision_phids = $request->getValue('revisionPHIDs');
    if (!$revision_phids) {
      return array();
    }

    if (count($revision_phids) > self::MAX_REVISIONS) {
      throw id(new ConduitException('ERR-INVALID-PARAMETER'))
        ->setErrorDescription(
          pht(
            'At most %d revisions can be requested at once.',
            self::MAX_REVISIONS));
    }

    $revisions = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withPHIDs($revision_phids)
      ->execute();
    if (!$revisions) {
      return array();
    }

    $xactions = id(new DifferentialTransactionQuery())
      ->setViewer($viewer)
      ->withObjectPHIDs(mpull($revisions, 'getPHID'))
      ->withTransactionTypes(array(DifferentialTransaction::TYPE_INLINE))
      ->needHandles(false)
      ->execute();

    $unresolved = array();
    foreach ($xactions as $xaction) {
      $comment = $xaction->getComment();
      if (!$comment) {
        continue;
      }
      $state = $comment->getFixedState();
      if (!PhabricatorInlineComment::isFixedStateDone($state)) {
        $unresolved[$xaction->getObjectPHID()] = true;
      }
    }

    return array_keys($unresolved);
  }

}
