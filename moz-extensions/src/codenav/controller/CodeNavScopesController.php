<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Returns the functions and classes of analyzed changesets of a diff, so
 * the diff view can offer to show all of one where it hides part of it
 * (see @{class:CodeNavScopeRanges}), and the first lines of their blocks,
 * to keep those around the top of the screen in sight (see
 * @{class:CodeNavBlockHeaders}).
 *
 * The diff view asks for many changesets at once, so a revision with many
 * files makes few requests.
 */
final class CodeNavScopesController extends PhabricatorController {

  // The most changesets one request may ask for.
  const MAX_CHANGESETS = 50;

  public function shouldRequireLogin() {
    return true;
  }

  public function handleRequest(AphrontRequest $request) {
    $viewer = $request->getViewer();

    if (!$request->isAjax()) {
      return new Aphront400Response();
    }

    $ids = array_unique(array_map(
      'intval',
      $request->getStrList('changesetIDs')));
    if (!$ids || count($ids) > self::MAX_CHANGESETS) {
      return new Aphront400Response();
    }

    $changesets = id(new DifferentialChangesetQuery())
      ->setViewer($viewer)
      ->withIDs($ids)
      ->execute();
    if (!$changesets) {
      return new Aphront404Response();
    }

    // All of one diff: it's analyzed as a whole.
    $diff = head($changesets)->getDiff();
    $diff_id = (int)$diff->getID();
    foreach ($changesets as $changeset) {
      if ((int)$changeset->getDiffID() !== $diff_id) {
        return new Aphront400Response();
      }
    }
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

    // Right after a diff is uploaded, it may not be analyzed yet: the
    // browser asks again later.
    $summaries = CodeNavAnalysisStorage::loadSummaries(array($diff_id));
    if (!isset($summaries[$diff_id])) {
      CodeNavAnalyzeDiffWorker::queueMissing(array($diff_id));
      return id(new AphrontAjaxResponse())
        ->setContent(array('pending' => true));
    }

    $analyzed = CodeNavAnalysisStorage::loadAnalyzedChangesetIDs(
      $diff_id,
      mpull($changesets, 'getID'));

    $out = array();
    foreach ($changesets as $changeset) {
      $changeset_id = (int)$changeset->getID();
      $result = array('scopes' => array(), 'headers' => array());
      if (isset($analyzed[$changeset_id])) {
        $result = $this->newResult($changeset, $diff_id);
      }
      $out[$changeset_id] = array(
        'scopes' => (object)$result['scopes'],
        'headers' => (object)$result['headers'],
      );
    }

    return id(new AphrontAjaxResponse())
      ->setContent(array('changesets' => (object)$out));
  }

  /**
   * One changeset at a time, so only one changeset's hunks and analyses
   * are in memory at once.
   */
  private function newResult(DifferentialChangeset $changeset, $diff_id) {
    $sides = array();
    foreach (array('old', 'new') as $side) {
      $analysis = CodeNavAnalysisStorage::loadFileAnalysis(
        $diff_id,
        $changeset->getID(),
        $side);
      if ($analysis) {
        $sides[$side] = $analysis;
      }
    }
    if (!$sides) {
      return array('scopes' => array(), 'headers' => array());
    }

    id(new DifferentialHunkQuery())
      ->setViewer($this->getViewer())
      ->withChangesets(array($changeset))
      ->needAttachToChangesets(true)
      ->execute();
    $text = CodeNavChangesetText::newFromHunks(
      $changeset->getHunks(),
      (int)$changeset->getChangeType());
    $changeset->attachHunks(array());

    return array(
      'scopes' => CodeNavScopeRanges::newFromAnalyses($sides, $text),
      'headers' => CodeNavBlockHeaders::newFromAnalyses($sides, $text),
    );
  }
}
