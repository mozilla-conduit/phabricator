<?php


class StoryQueryResult {
  /** feed_storydata.id of the last story examined */
  public int $lastID;
  /** @var PhabricatorStory[] */
  public array $stories;

  /**
   * @param int $lastID
   * @param PhabricatorStory[] $stories
   */
  public function __construct(int $lastID, array $stories) {
    $this->lastID = $lastID;
    $this->stories = $stories;
  }


}
