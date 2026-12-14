<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Returns which identifiers in a diff refer to symbols its stack introduces,
 * changes or removes, by position, so they can be marked before anyone
 * clicks them.
 */
final class CodeNavAnnotationsController extends PhabricatorController {

  public function shouldRequireLogin() {
    return true;
  }

  public function handleRequest(AphrontRequest $request) {
    $viewer = $request->getViewer();

    if (!$request->isAjax()) {
      return new Aphront400Response();
    }

    // Any changeset of the diff on the page identifies the diff.
    $changeset = id(new DifferentialChangesetQuery())
      ->setViewer($viewer)
      ->withIDs(array($request->getInt('changesetID')))
      ->executeOne();
    if (!$changeset) {
      return new Aphront404Response();
    }

    $diff = $changeset->getDiff();
    if (!$diff->getRevisionID()) {
      return new Aphront404Response();
    }

    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withIDs(array($diff->getRevisionID()))
      ->executeOne();
    if (!$revision) {
      return new Aphront404Response();
    }

    $repository = CodeNavContext::loadRepository($viewer, $revision);
    if (!CodeNavAnalyzeDiffWorker::isEnabledForRepository($repository)) {
      return new Aphront404Response();
    }

    $resolver = CodeNavStack::newResolver($viewer, $revision, $diff);

    // Analyses never change, so the marks only change when the stack does:
    // cache them by the diffs in it. The key includes every part, so a
    // viewer who sees fewer revisions gets marks computed from those.
    $cache = PhabricatorCaches::getMutableStructureCache();
    $cache_key = $this->getCacheKey($diff, $resolver);
    $marks = $cache->getKey($cache_key);
    if (!is_array($marks)) {
      $marks = $this->computeMarks($viewer, $diff, $resolver);
      $cache->setKey($cache_key, $marks, phutil_units('1 day in seconds'));
    }

    return id(new AphrontAjaxResponse())
      ->setContent(array(
        'diffID' => (int)$diff->getID(),
        'marks' => (object)$marks,
        'pending' => (bool)$resolver->getPendingParts(),
      ));
  }

  private function getCacheKey(
    DifferentialDiff $diff,
    CodeNavStackResolver $resolver
  ) {
    $parts = array();
    foreach ($resolver->getParts() as $part) {
      $parts[] = $part['depth'].':'.$part['diffID'].':'.
        ($part['summary'] ? 1 : 0);
    }
    return implode(
      ':',
      array(
        'codenav.marks',
        CodeNavDiffSummary::FORMAT,
        $diff->getID(),
        PhabricatorHash::digestForIndex(implode(',', $parts)),
      ));
  }

  private function computeMarks(
    PhabricatorUser $viewer,
    DifferentialDiff $diff,
    CodeNavStackResolver $resolver
  ) {
    $files = CodeNavAnalysisStorage::loadAllFileAnalyses($diff->getID());

    $marks = array();
    if ($files) {
      // Added lines tell calls this revision updated from ones it didn't.
      $changesets = id(new DifferentialChangesetQuery())
        ->setViewer($viewer)
        ->withIDs(array_keys($files))
        ->needHunks(true)
        ->execute();
      $changesets = mpull($changesets, null, 'getID');

      foreach ($files as $changeset_id => $sides) {
        $added = array();
        $file_changeset = idx($changesets, $changeset_id);
        if ($file_changeset) {
          $added = CodeNavChangesetText::newFromHunks(
            $file_changeset->getHunks())->getAddedLines();
        }
        $file_marks = $resolver->getMarks($sides, $added);
        if ($file_marks) {
          $marks[$changeset_id] = $file_marks;
        }
      }
    }

    return $marks;
  }
}
