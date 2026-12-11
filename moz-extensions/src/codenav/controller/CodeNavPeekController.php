<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Shows the code a popover item points to, so it can be read without
 * leaving the page. Since items point into diffs, the code is shown as a
 * small diff: e.g. a changed signature shows the old line and the new one.
 *
 * The browser sends back the item's target dictionary. It is untrusted (see
 * @{class:CodeNavTarget}): everything it names is loaded again with the
 * viewer's permissions and must belong together.
 *
 * Only diff targets can be peeked at. Searchfox has no way to fetch part of
 * a file at the revision it indexed, short of loading its whole source page.
 */
final class CodeNavPeekController extends PhabricatorController {

  // Target dictionaries are small; anything bigger isn't one.
  const MAX_TARGET_LENGTH = 1024;
  // Rows a peek can be grown by on either side. Each click adds at most
  // "Show All" rows, so this is only reached by asking for it directly.
  const MAX_MORE_ROWS = 5000;

  public function shouldRequireLogin() {
    return true;
  }

  public function handleRequest(AphrontRequest $request) {
    $viewer = $request->getViewer();

    if (!$request->isAjax()) {
      return new Aphront400Response();
    }

    $raw = (string)$request->getStr('target');
    if (strlen($raw) > self::MAX_TARGET_LENGTH) {
      return new Aphront400Response();
    }
    try {
      $dictionary = phutil_json_decode($raw);
    } catch (PhutilJSONParserException $ex) {
      return new Aphront400Response();
    }

    $target = CodeNavTarget::newFromDictionary($dictionary);
    if (!($target instanceof CodeNavDiffTarget)) {
      return new Aphront400Response();
    }

    $changeset = id(new DifferentialChangesetQuery())
      ->setViewer($viewer)
      ->withIDs(array($target->getChangesetID()))
      ->needHunks(true)
      ->executeOne();
    if (!$changeset ||
        (int)$changeset->getDiffID() !== $target->getDiffID()) {
      return new Aphront404Response();
    }

    $diff = $changeset->getDiff();
    if ((int)$diff->getRevisionID() !== $target->getRevisionID()) {
      return new Aphront404Response();
    }

    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withIDs(array($target->getRevisionID()))
      ->executeOne();
    if (!$revision) {
      return new Aphront404Response();
    }

    $path = $changeset->getFilename();
    $old_path = $changeset->getOldFile();

    $view = id(new CodeNavPeekView())
      ->setViewer($viewer)
      ->setPath($path)
      ->setOldPath($old_path)
      ->setMonogram($revision->getMonogram());

    $snippet = CodeNavPeekSnippet::newFromRows(
      CodeNavPeekSnippet::newRowsFromHunks($changeset->getHunks()),
      $target->getSide(),
      $target->getLine(),
      $target->getEndLine(),
      $this->getMoreRows($request, 'above'),
      $this->getMoreRows($request, 'below'));
    if ($snippet) {
      $view->setSnippet($snippet);
    } else {
      $view->setMessage(
        pht('This part of the file isn\'t in the diff. Open it to see it.'));
    }

    return id(new AphrontAjaxResponse())
      ->setContent(array(
        'markup' => hsprintf('%s', $view),
      ));
  }

  private function getMoreRows(AphrontRequest $request, $key) {
    $rows = $request->getInt($key, 0);
    return max(0, min(self::MAX_MORE_ROWS, (int)$rows));
  }
}
