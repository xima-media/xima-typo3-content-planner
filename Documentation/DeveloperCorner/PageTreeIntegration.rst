..  include:: /Includes.rst.txt

..  _page-tree-integration:

=======================
Page tree integration
=======================

..  contents:: Table of Contents
    :local:
    :depth: 2

The page tree status labels (and the optional comment count, see
:ref:`treeStatusInformation <extconf-treeStatusInformation>`) are added by
``AfterPageTreeItemsPreparedListener``, a regular PSR-14 listener for
``AfterPageTreeItemsPreparedEvent``. It needs no override of core classes.

How the data gets onto the tree
================================

The listener collects the UIDs of all pages in the event and loads their state
from the record state table with one query. The open comments of those pages
are counted with one grouped query. Pages without a state get an empty label,
which keeps the tree from inheriting the label of the parent page.

..  versionchanged:: 3.0
    Earlier versions XCLASSed core's page tree ``TreeController`` to select the
    status and comment columns of the ``pages`` table with the tree query. Since
    the state lives in its own table, the XCLASS and
    ``Configuration::overrideClasses()`` are gone and other extensions can
    override the ``TreeController`` without a conflict.
