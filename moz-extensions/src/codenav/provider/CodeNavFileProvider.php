<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Shows where a local variable or parameter is declared, if the identifier
 * is one.
 */
final class CodeNavFileProvider extends CodeNavProvider {

  public function getProviderName() {
    return pht('This File');
  }

  public function getProviderOrder() {
    return 1500;
  }

  public function isEnabledForRevision(CodeNavContext $context) {
    return $context->isAnalysisEnabled();
  }

  public function buildItems(CodeNavContext $context) {
    $occurrence = $context->getOccurrence();
    if (!$occurrence || $occurrence['role'] !== 'local' ||
        !$occurrence['declLine']) {
      return array();
    }

    $enclosing = $occurrence['enclosing'];
    if ($enclosing !== null) {
      $title = pht(
        'Local variable in %s',
        CodeNavItem::symbol(
          CodeNavFileAnalysis::getFunctionDisplayName($enclosing)));
    } else {
      $title = pht('Local variable');
    }

    $changeset = $context->getChangeset();
    $target = id(new CodeNavDiffTarget())
      ->setRevisionID($context->getRevision()->getID())
      ->setDiffID($changeset->getDiffID())
      ->setChangesetID($changeset->getID())
      ->setSide($context->getSide())
      ->setLine($occurrence['declLine'])
      ->setIsOnPage(true);

    return array(
      CodeNavItem::newLabel(pht('This File')),
      CodeNavItem::newLocation($title, $target)
        ->addDetail(
          pht(
            'Declared at %s:%s',
            $changeset->getFilename(),
            $occurrence['declLine'])),
    );
  }
}
