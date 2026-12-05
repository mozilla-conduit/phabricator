<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Turns on clickable identifiers on revision pages where a code navigation
 * provider has something to show.
 */
final class CodeNavEventListener extends PhabricatorEventListener {

  public function register() {
    $this->listen(PhabricatorEventType::TYPE_UI_DIDRENDERACTIONS);
  }

  public function handleEvent(PhutilEvent $event) {
    $object = $event->getValue('object');
    if (!($object instanceof DifferentialRevision) || !$object->getID()) {
      return;
    }

    $viewer = $event->getUser();
    if (!$viewer || !$viewer->isLoggedIn()) {
      return;
    }

    // Providers need the diff IDs, e.g. to check whether a new revision may
    // still become private.
    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withIDs(array($object->getID()))
      ->needDiffIDs(true)
      ->executeOne();
    if (!$revision) {
      return;
    }

    $context = id(new CodeNavContext())
      ->setViewer($viewer)
      ->setRevision($revision)
      ->setRepository(CodeNavContext::loadRepository($viewer, $revision));

    if (!CodeNavProvider::getEnabledProviders($context)) {
      return;
    }

    // Diffs are analyzed when they are uploaded, but the latest one may have
    // been uploaded before analysis was turned on, or its analysis may have
    // expired.
    $diff_ids = $revision->getDiffIDs();
    if ($diff_ids && $context->isAnalysisEnabled()) {
      CodeNavAnalyzeDiffWorker::queueIfMissing(max($diff_ids));
    }

    // The behavior can't declare these core dependencies itself.
    require_celerity_resource('javelin-quicksand');
    require_celerity_resource('javelin-request');
    require_celerity_resource('javelin-vector');
    require_celerity_resource('phuix-dropdown-menu');
    require_celerity_resource('phabricator-diff-changeset');
    require_celerity_resource('phabricator-keyboard-shortcut');

    require_celerity_resource('codenav-css', 'moz-extensions');
    Javelin::initBehavior('codenav-reveal', array(), 'moz-extensions');
    Javelin::initBehavior(
      'codenav',
      array(
        'popoverURI' => '/codenav/popover/',
        'peekURI' => '/codenav/peek/',
        'peekText' => pht('Show the code here'),
        'peekErrorText' => pht('Could not load the code.'),
        // Marks for identifiers the stack changes, if diffs are analyzed.
        'annotationsURI' => $context->isAnalysisEnabled()
          ? '/codenav/annotations/'
          : null,
        'loadingText' => pht('Loading...'),
        'errorText' => pht('Could not load symbol information.'),
        'timeoutText' => pht(
          'Symbol information is taking too long. Searchfox may be slow, '.
          'try again in a moment.'),
        'emptyText' => pht('Nothing found.'),
        'shortcutText' => pht(
          'Show symbol information for the identifier at the selection '.
          'or text cursor.'),
      ),
      'moz-extensions');
  }
}
