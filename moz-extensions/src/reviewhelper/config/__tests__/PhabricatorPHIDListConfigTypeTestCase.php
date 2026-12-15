<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class PhabricatorPHIDListConfigTypeTestCase extends PhabricatorTestCase {

  public function testControlIsLabelledForItsObjects() {
    $labels = array(
      'PhabricatorUserListConfigType' => pht('Users'),
      'PhabricatorRepositoryListConfigType' => pht('Repositories'),
      'PhabricatorUserOrProjectListConfigType' => pht('Users and Projects'),
    );

    foreach ($labels as $class => $label) {
      $control = id(new $class())->renderControl(
        new PhabricatorConfigOption(),
        '',
        null);

      $this->assertEqual(
        $label,
        $control->getLabel(),
        pht('`%s` should label its selector "%s".', $class, $label));
    }
  }

  public function testDisplayValueListsOnePHIDPerLine() {
    $display_value = id(new PhabricatorUserListConfigType())->getDisplayValue(
      new PhabricatorConfigOption(),
      new PhabricatorConfigEntry(),
      array('PHID-USER-one', 'PHID-USER-two'));

    $this->assertEqual(
      "PHID-USER-one\nPHID-USER-two",
      $display_value,
      pht('The display value should list one PHID per line.'));
  }

}
