<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * One line of a code navigation popover: a section label, a place in code,
 * a link, or a note. Providers describe what to show with items, and
 * @{class:CodeNavPopoverView} decides how they look.
 */
final class CodeNavItem extends Phobject {

  const TYPE_LABEL = 'label';
  const TYPE_LOCATION = 'location';
  const TYPE_LINK = 'link';
  const TYPE_MESSAGE = 'message';

  private $type;
  private $title;
  private $details = array();
  private $icon;
  private $target;
  private $href;
  private $isExternal = false;

  private function __construct($type, $title) {
    $this->type = $type;
    $this->title = $title;
  }

  /**
   * The heading of a section, e.g. "Searchfox".
   */
  public static function newLabel($title) {
    return new self(self::TYPE_LABEL, $title);
  }

  /**
   * A place in code, e.g. "Definition of Foo" pointing to a line. Put where
   * it is, e.g. "dom/base/Foo.cpp:12", and other context in details.
   */
  public static function newLocation($title, CodeNavTarget $target) {
    $item = new self(self::TYPE_LOCATION, $title);
    $item->target = $target;
    $item->icon = 'fa-code';
    return $item;
  }

  /**
   * A link that isn't a place in code, e.g. a search.
   */
  public static function newLink($title, $href, $icon) {
    $item = new self(self::TYPE_LINK, $title);
    $item->href = $href;
    $item->icon = $icon;
    return $item;
  }

  /**
   * A note, e.g. that nothing was found.
   */
  public static function newMessage($text, $icon = 'fa-info-circle') {
    $item = new self(self::TYPE_MESSAGE, $text);
    $item->icon = $icon;
    return $item;
  }

  /**
   * Show a symbol, e.g. "Foo::Init" or "Init(int aCount)", in a monospace
   * font. Use it for arguments of pht(), so the prose around symbols stays
   * translatable and providers never build markup themselves:
   *
   *   pht('Definition of %s', CodeNavItem::symbol('Foo::Init'))
   */
  public static function symbol($name) {
    return phutil_tag('code', array('class' => 'codenav-symbol'), $name);
  }

  public function getType() {
    return $this->type;
  }

  public function getTitle() {
    return $this->title;
  }

  /**
   * Add a line shown below the title, e.g. the file and line, or what
   * changed. Text, or the result of pht() with @{method:symbol} arguments.
   */
  public function addDetail($detail) {
    $this->details[] = $detail;
    return $this;
  }

  public function getDetails() {
    return $this->details;
  }

  public function setIcon($icon) {
    $this->icon = $icon;
    return $this;
  }

  public function getIcon() {
    return $this->icon;
  }

  /**
   * @return CodeNavTarget|null
   */
  public function getTarget() {
    return $this->target;
  }

  public function getHref() {
    if ($this->target) {
      return $this->target->getURI();
    }
    return $this->href;
  }

  /**
   * Mark a link as going to another site, so it opens in a new window.
   * Location items know this from their target.
   */
  public function setIsExternal($is_external) {
    $this->isExternal = (bool)$is_external;
    return $this;
  }

  public function isExternal() {
    if ($this->target) {
      return $this->target->isExternal();
    }
    return $this->isExternal;
  }
}
