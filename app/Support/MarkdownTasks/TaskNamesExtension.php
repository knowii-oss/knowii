<?php

namespace App\Support\MarkdownTasks;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;

/**
 * The box of a task has a name for a screen reader: "Done", checked or not checked, before the words of the task. The words are not the
 * name, because they come right after the box and a person would hear them twice.
 */
final class TaskNamesExtension implements ExtensionInterface
{
    private const string NAME = 'Done';

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof TaskListItemMarker) {
                    $node->data->set('attributes/aria-label', self::NAME);
                }
            }
        });
    }
}
