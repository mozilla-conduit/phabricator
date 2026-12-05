<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class PhabricatorCodeNavApplication extends PhabricatorApplication {

  public function getName() {
    return pht('Code Navigation');
  }

  public function getShortDescription() {
    return pht('Symbol Information in Diffs');
  }

  public function getBaseURI() {
    return '/codenav/';
  }

  public function getIcon() {
    return 'fa-code';
  }

  public function isLaunchable() {
    return false;
  }

  public function getRoutes() {
    return array(
      '/codenav/' => array(
        'popover/' => 'CodeNavPopoverController',
        'annotations/' => 'CodeNavAnnotationsController',
        'peek/' => 'CodeNavPeekController',
      ),
    );
  }
}
