<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavStackResolverTestCase extends PhabricatorTestCase {

  private function newEvent($type, $key, $changeset_id, $line) {
    return array(
      'type' => $type,
      'key' => $key,
      'name' => last(explode('::', $key)),
      'kind' => 'method',
      'changesetID' => $changeset_id,
      'path' => 'dom/Foo.cpp',
      'side' => ($type === CodeNavDiffSummary::EVENT_REMOVED) ? 'old' : 'new',
      'line' => $line,
      'endLine' => $line + 4,
    );
  }

  private function newPart($id, $depth, ?CodeNavDiffSummary $summary) {
    return array(
      'revisionID' => $id,
      'monogram' => 'D'.$id,
      'title' => 'Revision '.$id,
      'diffID' => $id * 10,
      'depth' => $depth,
      'summary' => $summary,
    );
  }

  private function newUse(
    $changeset_id,
    $line,
    $enclosing,
    $resolved,
    array $candidates
  ) {
    return array(
      'changesetID' => $changeset_id,
      'path' => 'dom/Bar.cpp',
      'line' => $line,
      'col' => 2,
      'enclosing' => $enclosing,
      'resolved' => $resolved,
      'candidates' => $candidates,
    );
  }

  /**
   * D1 introduces Foo::Init and Bar::Init, D2 (this revision) uses Init in
   * a method of Foo, D3 removes Foo::Init.
   */
  private function newResolver() {
    $d1 = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('introduced', 'cpp:ns::Foo::Init', 11, 5))
      ->addEvent($this->newEvent('introduced', 'cpp:ns::Bar::Init', 11, 9))
      ->addKnownKey('cpp:ns::Foo::Init')
      ->addKnownKey('cpp:ns::Bar::Init');

    $d2 = id(new CodeNavDiffSummary())
      ->addUse('Init', $this->newUse(
        21, 7, 'cpp:ns::Foo::Run', null,
        array('cpp:ns::Foo::Init', 'cpp:ns::Init', 'cpp:Init')))
      ->addUse('Init', $this->newUse(
        21, 8, 'cpp:ns::Foo::Run', null,
        array('cpp:ns::Foo::Init', 'cpp:ns::Init', 'cpp:Init')))
      ->addUse('Init', $this->newUse(
        21, 30, 'cpp:ns::Baz::Go', 'cpp:ns::Bar::Init', array()));

    $d3 = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('removed', 'cpp:ns::Foo::Init', 31, 5));

    return new CodeNavStackResolver(array(
      $this->newPart(3, 1, $d3),
      $this->newPart(1, -1, $d1),
      $this->newPart(2, 0, $d2),
    ));
  }

  public function testResolve() {
    $resolver = $this->newResolver();

    $this->assertEqual(
      array('cpp:ns::Bar::Init', CodeNavStackResolver::CERTAIN),
      $resolver->resolve('cpp:ns::Bar::Init', array()));
    $this->assertEqual(
      array('cpp:ns::Foo::Init', CodeNavStackResolver::LIKELY),
      $resolver->resolve(null, array('cpp:ns::Foo::Init', 'cpp:Init')),
      pht('The first candidate the stack defines.'));
    $this->assertEqual(
      array(null, null),
      $resolver->resolve(null, array('cpp:Other')));

    $keys = $resolver->getKeysNamed('Init');
    sort($keys);
    $this->assertEqual(array('cpp:ns::Bar::Init', 'cpp:ns::Foo::Init'), $keys);
  }

  public function testDescribe() {
    $resolver = $this->newResolver();
    $description = $resolver->describe('cpp:ns::Foo::Init');

    $this->assertEqual(
      array('introduced D1', 'removed D3'),
      array_map(
        function ($event) {
          return $event['type'].' '.$event['part']['monogram'];
        },
        $description['events']));

    // Both uses in Foo::Run are grouped; the one resolved to Bar::Init is
    // not a use of Foo::Init.
    $this->assertEqual(1, count($description['uses']));
    $this->assertEqual(
      'cpp:ns::Foo::Run',
      $description['uses'][0]['enclosing']);
    $this->assertEqual(2, count($description['uses'][0]['locations']));

    // D3 removes it later in the stack, which is not a problem for D2.
    $this->assertEqual(null, $description['removedBy']);

    $this->assertEqual(null, $resolver->describe('cpp:ns::Unrelated'));
  }

  private static function toHTML(array $values) {
    $html = array();
    foreach ($values as $value) {
      $html[] = hsprintf('%s', $value)->getHTMLContent();
    }
    return $html;
  }

  public function testItems() {
    $description = $this->newResolver()->describe('cpp:ns::Foo::Init');

    $introduced = CodeNavStackProvider::newEventItem(
      $description['events'][0]);
    $this->assertEqual(
      'Introduced in D1: Revision 1',
      $introduced->getTitle());
    $this->assertEqual(
      array('dom/Foo.cpp:5'),
      self::toHTML($introduced->getDetails()));
    $this->assertEqual('/D1?id=10#C11NL5', $introduced->getHref());
    $this->assertEqual(
      array(
        'type' => 'diff',
        'revisionID' => 1,
        'diffID' => 10,
        'changesetID' => 11,
        'side' => 'new',
        'line' => 5,
        'endLine' => 9,
      ),
      $introduced->getTarget()->toDictionary());

    $use = CodeNavStackProvider::newUseItem($description['uses'][0]);
    $this->assertEqual('Used here', $use->getTitle());
    $this->assertEqual(
      array(
        'Inside <code class="codenav-symbol">Foo::Run()</code>',
        'dom/Bar.cpp:7 and 1 more',
      ),
      self::toHTML($use->getDetails()));

    $signature = $this->newEvent('signature', 'cpp:ns::Foo::Sig', 11, 3);
    $signature['oldSignature'] = '(int aCount)';
    $signature['newSignature'] = '(int aCount, bool aFlag)';
    // Summaries stored before events had end lines.
    unset($signature['endLine']);
    $item = CodeNavStackProvider::newEventItem(array(
      'type' => 'signature',
      'part' => $this->newPart(2, 0, null),
      'event' => $signature,
    ));
    $this->assertEqual('Signature changed here', $item->getTitle());
    $this->assertEqual(
      array(
        'dom/Foo.cpp:3',
        'Signature changed from '.
          '<code class="codenav-symbol">Sig(int aCount)</code> to '.
          '<code class="codenav-symbol">Sig(int aCount, bool aFlag)</code>',
      ),
      self::toHTML($item->getDetails()));
    $this->assertEqual(null, $item->getTarget()->getEndLine());
  }

  public function testClickedUseIsLeftOut() {
    $resolver = $this->newResolver();
    $changeset = id(new DifferentialChangeset())->setID(21);

    // Two uses of Foo::Init in this revision: clicking one leaves the other.
    $uses = $resolver->describe('cpp:ns::Foo::Init')['uses'];
    $context = id(new CodeNavContext())
      ->setChangeset($changeset)
      ->setPosition('new', 7, 2);
    $left = CodeNavStackProvider::withoutClickedUse($uses, $context);
    $this->assertEqual(1, count($left));
    $this->assertEqual(
      array(8),
      ipull($left[0]['locations'], 'line'));

    // Another column on the same line is another identifier.
    $context->setPosition('new', 7, 20);
    $left = CodeNavStackProvider::withoutClickedUse($uses, $context);
    $this->assertEqual(
      array(7, 8),
      ipull($left[0]['locations'], 'line'));

    // The old side has no uses.
    $context->setPosition('old', 7, 2);
    $this->assertEqual(
      $uses,
      CodeNavStackProvider::withoutClickedUse($uses, $context));

    // A use that is the only one in its function goes away entirely.
    $uses = $resolver->describe('cpp:ns::Bar::Init')['uses'];
    $context->setPosition('new', 30, 2);
    $this->assertEqual(
      array(),
      CodeNavStackProvider::withoutClickedUse($uses, $context));
  }

  public function testClickedEventHasNoLink() {
    $here = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('introduced', 'cpp:ns::Foo::Init', 11, 5))
      ->addKnownKey('cpp:ns::Foo::Init');
    $resolver = new CodeNavStackResolver(array(
      $this->newPart(1, 0, $here),
    ));
    $event = $resolver->describe('cpp:ns::Foo::Init')['events'][0];

    $context = id(new CodeNavContext())
      ->setChangeset(id(new DifferentialChangeset())->setID(11))
      ->setPosition('new', 5, 6);
    $position = CodeNavStackProvider::getClickedPosition($context);
    $this->assertTrue(CodeNavStackProvider::isEventAt($event, $position));

    // Still says what happened there, without linking to it.
    $item = CodeNavStackProvider::newEventItem($event, true);
    $this->assertEqual(CodeNavItem::TYPE_MESSAGE, $item->getType());
    $this->assertEqual('Introduced here', $item->getTitle());
    $this->assertEqual(null, $item->getTarget());

    // Another line, side or file is somewhere else.
    $elsewhere = array(
      'line' => id(new CodeNavContext())
        ->setChangeset(id(new DifferentialChangeset())->setID(11))
        ->setPosition('new', 9, 6),
      'side' => id(new CodeNavContext())
        ->setChangeset(id(new DifferentialChangeset())->setID(11))
        ->setPosition('old', 5, 6),
      'file' => id(new CodeNavContext())
        ->setChangeset(id(new DifferentialChangeset())->setID(12))
        ->setPosition('new', 5, 6),
    );
    foreach ($elsewhere as $label => $other) {
      $this->assertFalse(
        CodeNavStackProvider::isEventAt(
          $event,
          CodeNavStackProvider::getClickedPosition($other)),
        $label);
    }

    // Only events of this revision are where the viewer is.
    $below = new CodeNavStackResolver(array(
      $this->newPart(1, -1, $here),
      $this->newPart(2, 0, new CodeNavDiffSummary()),
    ));
    $event = $below->describe('cpp:ns::Foo::Init')['events'][0];
    $this->assertFalse(CodeNavStackProvider::isEventAt($event, $position));
  }

  public function testRemovedBelow() {
    $removed = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('removed', 'cpp:ns::Foo::Init', 11, 5))
      ->addKnownKey('cpp:ns::Foo::Init');
    $user = id(new CodeNavDiffSummary())
      ->addUse('Init', $this->newUse(
        21, 7, 'cpp:ns::Foo::Run', 'cpp:ns::Foo::Init', array()));

    $resolver = new CodeNavStackResolver(array(
      $this->newPart(1, -1, $removed),
      $this->newPart(2, 0, $user),
    ));

    $description = $resolver->describe('cpp:ns::Foo::Init');
    $this->assertEqual('D1', $description['removedBy']['monogram']);
  }

  public function testMarks() {
    $below = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('signature', 'cpp:ns::Foo::Sig', 11, 3))
      ->addEvent($this->newEvent('removed', 'cpp:ns::Foo::Gone', 11, 4))
      ->addEvent($this->newEvent('introduced', 'cpp:ns::Foo::New', 11, 5))
      ->addKnownKey('cpp:ns::Foo::Sig')
      ->addKnownKey('cpp:ns::Foo::New');
    $self = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('removed', 'cpp:ns::Foo::Mine', 21, 2));

    $resolver = new CodeNavStackResolver(array(
      $this->newPart(1, -1, $below),
      $this->newPart(2, 0, $self),
    ));

    $new = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'occurrences' => array(
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('Sig', 10, array(
          'call' => true,
          'resolved' => 'cpp:ns::Foo::Sig',
        )),
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('Gone', 11, array(
          'candidates' => array('cpp:ns::Foo::Gone'),
          'call' => true,
        )),
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('New', 12, array(
          'candidates' => array('cpp:ns::Foo::New'),
        )),
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('New', 13, array(
          'role' => 'local',
        )),
      ),
    ));
    $old = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'occurrences' => array(
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('Mine', 2, array(
          'role' => 'declaration',
          'key' => 'cpp:ns::Foo::Mine',
        )),
      ),
    ));

    $marks = $resolver->getMarks(array('old' => $old, 'new' => $new), array());
    $this->assertEqual(
      array(
        array('old', 2, 2, 4, 'removed'),
        array('new', 10, 2, 3, 'signature'),
        array('new', 12, 2, 3, 'defined'),
      ),
      $marks,
      pht(
        '"Gone" is not a known key here, so it isn\'t resolved; locals are '.
        'never marked.'));

    // A call on a line this revision added was written for the new
    // signature.
    $self_signature = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('signature', 'cpp:ns::Foo::Sig', 21, 3));
    $resolver = new CodeNavStackResolver(array(
      $this->newPart(2, 0, $self_signature),
    ));
    $this->assertEqual(
      array(array('new', 10, 2, 3, 'changed')),
      $resolver->getMarks(array('new' => $new), array(10 => true)));
  }

  public function testAddedOverloadsAreNotMarked() {
    // D1 adds an overload of a function that existed before the stack. Its
    // uses aren't marked, but the popover tells about the overload.
    $d1 = id(new CodeNavDiffSummary())
      ->addEvent($this->newEvent('overload', 'cpp:ns::ParseInteger', 11, 5))
      ->addKnownKey('cpp:ns::ParseInteger');
    $resolver = new CodeNavStackResolver(array(
      $this->newPart(1, 0, $d1),
    ));

    $this->assertEqual(
      null,
      $resolver->getLatestEventUpToSelf('cpp:ns::ParseInteger'));
    $description = $resolver->describe('cpp:ns::ParseInteger');
    $this->assertEqual('overload', $description['events'][0]['type']);

    $item = CodeNavStackProvider::newEventItem($description['events'][0]);
    $this->assertEqual('Overload added here', $item->getTitle());
  }

  public function testFallbackByName() {
    // D5 introduces the field NumberWithUnit::mValue and a function named
    // mValue elsewhere.
    $field = $this->newEvent(
      'introduced',
      'cpp:mozilla::NumberWithUnit::mValue',
      11,
      5);
    $field['kind'] = 'field';
    $function = $this->newEvent('introduced', 'cpp:other::mValue', 11, 9);
    $function['kind'] = 'function';
    $d5 = id(new CodeNavDiffSummary())
      ->addEvent($field)
      ->addEvent($function)
      ->addKnownKey('cpp:mozilla::NumberWithUnit::mValue')
      ->addKnownKey('cpp:other::mValue');
    $resolver = new CodeNavStackResolver(array(
      $this->newPart(5, -1, $d5),
      $this->newPart(6, 0, id(new CodeNavDiffSummary())),
    ));

    // "mValue = parsed.mValue;" in SVGLength::SetValueFromString: the left
    // one is SVGLength's own member, which the stack doesn't change.
    $bare = array(
      'role' => 'other',
      'key' => null,
      'resolved' => null,
      'candidates' => array(
        'cpp:mozilla::SVGLength::mValue',
        'cpp:mozilla::mValue',
        'cpp:mValue',
      ),
    );
    $this->assertEqual(
      array(array(), null),
      CodeNavStackProvider::chooseKeys($resolver, $bare, 'mValue'));

    // "x->mValue" with an unknown type of "x" can be any member named so,
    // but not a function.
    $member = array(
      'role' => 'member',
      'key' => null,
      'resolved' => null,
      'candidates' => array(),
    );
    $this->assertEqual(
      array(
        array('cpp:mozilla::NumberWithUnit::mValue'),
        CodeNavStackResolver::POSSIBLY,
      ),
      CodeNavStackProvider::chooseKeys($resolver, $member, 'mValue'));

    // Without an analysis, every symbol with the name.
    list($keys, $certainty) = CodeNavStackProvider::chooseKeys(
      $resolver,
      null,
      'mValue');
    sort($keys);
    $this->assertEqual(
      array('cpp:mozilla::NumberWithUnit::mValue', 'cpp:other::mValue'),
      $keys);
    $this->assertEqual(CodeNavStackResolver::POSSIBLY, $certainty);

    // "parsed.mValue" with a known type resolves to the field.
    $resolved = array(
      'role' => 'member',
      'key' => null,
      'resolved' => null,
      'candidates' => array('cpp:mozilla::NumberWithUnit::mValue'),
    );
    $this->assertEqual(
      array(
        array('cpp:mozilla::NumberWithUnit::mValue'),
        CodeNavStackResolver::LIKELY,
      ),
      CodeNavStackProvider::chooseKeys($resolver, $resolved, 'mValue'));
  }

  public function testPendingParts() {
    $resolver = new CodeNavStackResolver(array(
      $this->newPart(1, -1, null),
      $this->newPart(2, 0, new CodeNavDiffSummary()),
    ));
    $this->assertEqual(
      array('D1'),
      ipull($resolver->getPendingParts(), 'monogram'));
  }
}
