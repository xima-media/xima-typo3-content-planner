..  include:: /Includes.rst.txt

..  _planner_utility:

=======================
Planner Utility
=======================

The :php:`PlannerUtility` can be used to easily interact programmatically with the content planner.

..  note::

    :php:`PlannerUtility` is a thin static facade. Internally it delegates to the injectable
    :php:`Xima\XimaTypo3ContentPlanner\Service\PlannerService`, which holds the actual logic
    with its collaborators (:php:`StatusRepository`, :php:`RecordRepository`,
    :php:`CommentRepository`, :php:`BackendUserRepository`) as constructor-injected
    dependencies. Wherever constructor injection is available - controllers, event listeners,
    other services - inject :php:`PlannerService` directly instead of calling the static
    facade; it is easier to test and makes the dependency explicit. The facade remains the
    documented, stable entry point for third-party code that has no container access (e.g.
    a one-off CLI script or a legacy hook).

    :php:`PlannerUtility::generateTodoForComment()` and :php:`PlannerUtility::hasComments()`
    are pure helper functions with no collaborators; they stay directly on the facade and are
    not part of :php:`PlannerService`.

..  php:namespace:: Xima\XimaTypo3ContentPlanner\Utility

..  php:class:: PlannerUtility

    Utility class to use content planner functionalities.

    ..  php:method:: getListOfStatus()

        Simple function to get a list of all available status.

        :returntype: :php:`array`

    ..  php:method:: updateStatusForRecord($table, $uid, $status, $assignee = null)

        Simple function to update the status of a record.

        :param string $table: Table name of the record.
        :param int $uid: UID of the record.
        :param \Xima\XimaTypo3ContentPlanner\Domain\Model\Status|int|string $status: Status object, UID or title of the status.
        :param \Xima\XimaTypo3ContentPlanner\Domain\Model\BackendUser|int|string|null $assignee: Optional user object, UID or username of the assignee.
        :returntype: :php:`void`

    ..  php:method:: getStatusOfRecord($table, $uid)

        Simple function to get the status of a record.

        :param string $table: Table name of the record.
        :param int $uid: UID of the record.
        :returntype: :php:`\Xima\XimaTypo3ContentPlanner\Domain\Model\Status|null`

    ..  php:method:: getStatus($identifier)

        Simple function to get a status.

        :param int|string $identifier: UID or title of the status record.
        :returntype: :php:`\Xima\XimaTypo3ContentPlanner\Domain\Model\Status|null`

    ..  php:method:: getCommentsOfRecord($table, $uid, $raw = false, $showResolved = false)

        Simple function to fetch all comments of a record.

        :param string $table: Table name of the record.
        :param int $uid: UID of the record.
        :param bool $raw: Get raw comment records instead of optimized DTOs.
        :param bool $showResolved: Include resolved comments and replies. By default they are omitted.
        :returntype: :php:`array`

    ..  php:method:: addCommentsToRecord($table, $uid, $comments, $author = null, $parentUid = 0)

        Simple function to add comment(s) to a content planner record. If the DataHandler rejects the write, for example because the current backend user lacks permission to create comments or to see the record, a :php:`\RuntimeException` is thrown. DataHandler saves record by record, so when several comments are passed, those accepted before the error stay saved.

        :param string $table: Table name of the record.
        :param int $uid: UID of the record.
        :param array|string $comments: Single comment string or array of multiple comments in a row.
        :param \Xima\XimaTypo3ContentPlanner\Domain\Model\BackendUser|int|string|null $author: Optional user object, UID or username of the author. Only administrators (including the CLI user) can attribute a comment to someone else, for any other backend user the current user is stored as the author.
        :param int $parentUid: UID of the parent comment to reply to. Must belong to the same record, otherwise an :php:`\InvalidArgumentException` is thrown. ``0`` creates a top-level comment. If it identifies an existing reply rather than a root comment, the new comment is attached to that reply's root comment instead.
        :returntype: :php:`void`

    ..  php:method:: generateTodoForComment($todos)

        Simple function to generate the html todo markup for a comment to easily insert them into the comment content.

        :param array $todos: Array of todo strings.
        :returntype: :php:`string`

    ..  php:method:: clearCommentsOfRecord($table, $uid, $like = null)

        Simple function to clear all comment(s) of a content planner record.

        :param string $table: Table name of the record.
        :param int $uid: UID of the record.
        :param string|null $like: Optional string to filter comments by content.
        :returntype: :php:`void`

    ..  php:method:: hasComments($record)

        Simple function to check whether a record has comments.

        :param array $record: Record array containing the content planner comment counter field.
        :returntype: :php:`bool`

..  seealso::

    View the sources on GitHub:

    -   `PlannerUtility <https://github.com/xima-media/xima-typo3-content-planner/blob/main/Classes/Utility/PlannerUtility.php>`__
