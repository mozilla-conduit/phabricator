<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * A source of information about identifiers in diffs. Each provider adds one
 * section to the popover shown when an identifier is clicked.
 */
abstract class CodeNavProvider extends Phobject {

  /**
   * The name of the provider's section, e.g. "Searchfox". Also shown when
   * the provider fails.
   */
  abstract public function getProviderName();

  /**
   * Lower orders are shown first.
   */
  public function getProviderOrder() {
    return 1000;
  }

  /**
   * Whether the provider can say anything about identifiers in this revision.
   * Code navigation is only offered on revisions where at least one provider
   * is enabled. The context has no changeset and no name.
   */
  abstract public function isEnabledForRevision(CodeNavContext $context);

  /**
   * Build this provider's section of the popover: a label item followed by
   * the items, or an empty list to leave the section out.
   *
   * @return list<CodeNavItem>
   */
  abstract public function buildItems(CodeNavContext $context);

  final public static function getAllProviders() {
    return id(new PhutilClassMapQuery())
      ->setAncestorClass(__CLASS__)
      ->setSortMethod('getProviderOrder')
      ->execute();
  }

  /**
   * @return list<CodeNavProvider>
   */
  final public static function getEnabledProviders(CodeNavContext $context) {
    $providers = array();
    foreach (self::getAllProviders() as $provider) {
      try {
        $is_enabled = $provider->isEnabledForRevision($context);
      } catch (Throwable $ex) {
        MozLogger::log(
          'Code navigation provider failed',
          'codenav.provider.error',
          array('Fields' => array(
            'provider' => get_class($provider),
            'error' => $ex->getMessage(),
          )));
        $is_enabled = false;
      }

      if ($is_enabled) {
        $providers[] = $provider;
      }
    }
    return $providers;
  }

  /**
   * Build the provider's section, or a one-line note in its place if the
   * provider fails, so one failing provider never hides the others.
   *
   * @return list<CodeNavItem>
   */
  final public function buildItemsSafely(CodeNavContext $context) {
    try {
      return $this->buildItems($context);
    } catch (Throwable $ex) {
      MozLogger::log(
        'Code navigation provider failed',
        'codenav.provider.error',
        array('Fields' => array(
          'provider' => get_class($this),
          'error' => $ex->getMessage(),
        )));

      return array(
        CodeNavItem::newLabel($this->getProviderName()),
        CodeNavItem::newMessage(
          pht('This information is unavailable right now.'),
          'fa-exclamation-triangle'),
      );
    }
  }
}
