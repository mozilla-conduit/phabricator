<?php

/*
 * Queries feed stories, paging by feed story ID.
 */

final class FeedQueryIDConduitAPIMethod extends FeedConduitAPIMethod {

  private const VIEW_TYPES = array('data', 'html', 'html-summary', 'text');

  public function getAPIMethodName() {
    return 'feed.query_id';
  }

  public function getMethodStatus() {
    return self::METHOD_STATUS_UNSTABLE;
  }

  public function getMethodDescription() {
    return pht('Query the feed for stories, paging by feed story ID');
  }

  private function getDefaultLimit() {
    return 100;
  }

  protected function defineParamTypes() {
    return array(
      'limit' => 'optional int (default '.$this->getDefaultLimit().')',
      'after' => 'optional int',
      'before' => 'optional int',
      'view' => 'optional string ('.implode(', ', self::VIEW_TYPES).')',
    );
  }

  protected function defineErrorTypes() {
    return array(
      'ERR-UNKNOWN-TYPE' =>
        pht(
          'Unsupported view type, possibles are: %s',
          implode(', ', self::VIEW_TYPES)),
    );
  }

  protected function defineReturnType() {
    return 'nonempty dict';
  }

  protected function execute(ConduitAPIRequest $request) {
    $results = array();

    $pager = id(new AphrontCursorPagerView());
    $user = $request->getUser();

    $view_type = $request->getValue('view');
    if (!$view_type) {
      $view_type = 'data';
    }

    $query = (new PhabricatorFeedIDQuery())
      ->setOrder('oldest')
      ->setViewer($user);

    $after = $request->getValue('after');
    if (phutil_nonempty_scalar($after)) {
      $pager->setAfterID($after);
    }

    $before = $request->getValue('before');
    if (phutil_nonempty_scalar($before)) {
      $pager->setBeforeID($before);
    }

    $limit = $request->getValue('limit');
    if (!$limit) {
      $limit = $this->getDefaultLimit();
    }
    $pager->setPageSize($limit);

    $stories = $query->executeWithCursorPager($pager);

    if ($stories) {
      foreach ($stories as $story) {

        $story_data = $story->getStoryData();

        $data = null;

        try {
          $view = $story->renderView();
        } catch (Exception $ex) {
          // When stories fail to render, just fail that story.
          phlog($ex);
          continue;
        }

        $view->setEpoch($story->getEpoch());
        $view->setUser($user);

        switch ($view_type) {
          case 'html':
            $data = $view->render();
          break;
          case 'html-summary':
            $data = $view->render();
          break;
          case 'data':
            $data = array(
              'id' => $story_data->getID(),
              'phid' => $story_data->getPHID(),
              'class' => $story_data->getStoryType(),
              'epoch' => $story_data->getEpoch(),
              'authorPHID' => $story_data->getAuthorPHID(),
              'chronologicalKey' => $story_data->getChronologicalKey(),
              'data' => $story_data->getStoryData(),
            );
          break;
          case 'text':
            $data = array(
              'id' => $story_data->getID(),
              'phid' => $story_data->getPHID(),
              'class' => $story_data->getStoryType(),
              'epoch' => $story_data->getEpoch(),
              'authorPHID' => $story_data->getAuthorPHID(),
              'chronologicalKey' => $story_data->getChronologicalKey(),
              'objectPHID' => $story->getPrimaryObjectPHID(),
              'text' => $story->renderText(),
            );
          break;
          default:
            throw new ConduitException('ERR-UNKNOWN-TYPE');
        }

        $results[] = $data;
      }
    }

    $result = array(
      'data' => $results,
    );

    return $this->addPagerResults($result, $pager);
  }
}
