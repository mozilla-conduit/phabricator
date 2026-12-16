<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Renders the popover for an identifier clicked in a diff.
 */
final class CodeNavPopoverController extends PhabricatorController {

  // Characters of the identifier's line kept before and after it.
  const MAX_CONTEXT = 200;

  // Lookups can make the server query Searchfox, so they need a login, like
  // the rest of the feature (see CodeNavEventListener).
  public function shouldRequireLogin() {
    return true;
  }

  public function handleRequest(AphrontRequest $request) {
    $viewer = $request->getViewer();

    if (!$request->isAjax()) {
      return new Aphront400Response();
    }

    $name = $request->getStr('name');
    if (!CodeNavContext::isValidName($name)) {
      return new Aphront400Response();
    }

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

    // The diff IDs tell whether a new revision may still become private.
    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withIDs(array($diff->getRevisionID()))
      ->needDiffIDs(true)
      ->executeOne();
    if (!$revision) {
      return new Aphront404Response();
    }

    $context = id(new CodeNavContext())
      ->setViewer($viewer)
      ->setRevision($revision)
      ->setRepository(CodeNavContext::loadRepository($viewer, $revision))
      ->setChangeset($changeset)
      ->setName($name)
      ->setSurroundingText(
        substr((string)$request->getStr('before'), -self::MAX_CONTEXT),
        substr((string)$request->getStr('after'), 0, self::MAX_CONTEXT))
      ->setPosition(
        $request->getStr('side'),
        $request->getInt('line'),
        $request->getInt('col'));

    $items = array();
    foreach (CodeNavProvider::getEnabledProviders($context) as $provider) {
      foreach ($provider->buildItemsSafely($context) as $item) {
        $items[] = $item;
      }
    }

    $view = id(new CodeNavPopoverView())
      ->setViewer($viewer)
      ->setName($name)
      ->setItems($items);

    return id(new AphrontAjaxResponse())
      ->setContent(array(
        'markup' => hsprintf('%s', $view),
      ));
  }
}
