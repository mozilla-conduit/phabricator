<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Renders the items of a code navigation popover as an action list.
 *
 * Items with a target carry its dictionary as metadata of a "codenav-item"
 * sigil, so the browser can tell where they point; see
 * @{class:CodeNavTarget}.
 */
final class CodeNavPopoverView extends AphrontView {

  private $items = array();
  private $name;

  /**
   * @param list<CodeNavItem> $items
   */
  public function setItems(array $items) {
    assert_instances_of($items, 'CodeNavItem');
    $this->items = $items;
    return $this;
  }

  /**
   * The identifier the popover is about, to say that nothing was found for
   * it if there are no items.
   */
  public function setName($name) {
    $this->name = $name;
    return $this;
  }

  public function render() {
    $list = id(new PhabricatorActionListView())
      ->setViewer($this->getViewer())
      ->addClass('codenav-popover');

    $items = $this->items;
    if (!$items) {
      $items[] = CodeNavItem::newMessage(
        pht('Nothing found for %s.', CodeNavItem::symbol((string)$this->name)));
    }

    foreach ($items as $item) {
      $list->addAction($this->newActionView($item));
    }

    return $list;
  }

  private function newActionView(CodeNavItem $item) {
    $action = new PhabricatorActionView();

    if ($item->getType() === CodeNavItem::TYPE_LABEL) {
      return $action
        ->setType(PhabricatorActionView::TYPE_LABEL)
        ->setName($item->getTitle());
    }

    $details = $item->getDetails();
    if ($details) {
      $name = array(
        phutil_tag(
          'span',
          array('class' => 'codenav-entry-title'),
          $item->getTitle()),
      );
      foreach ($details as $detail) {
        $name[] = phutil_tag(
          'span',
          array('class' => 'codenav-entry-detail'),
          $detail);
      }
    } else {
      $name = $item->getTitle();
    }

    $action
      ->setName($name)
      ->setIcon($item->getIcon());

    if ($item->getType() === CodeNavItem::TYPE_MESSAGE) {
      return $action->setDisabled(true);
    }

    $action
      ->setHref($item->getHref())
      ->setOpenInNewWindow($item->isExternal());

    $target = $item->getTarget();
    if ($target) {
      $action
        ->addSigil('codenav-item')
        ->setMetadata(array('target' => $target->toDictionary()));
    }

    return $action;
  }
}
