<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Adds a UI-only "stopped" flag to messages (Part II: the user pressed Stop on a streamed answer).
 *
 * Set on the user turn whose answer was aborted. Never sent to the Messages API.
 */
class AddStoppedToMessages extends BaseMigration
{
    /**
     * Change Method.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('messages')
            ->addColumn('stopped', 'boolean', ['null' => false, 'default' => false])
            ->update();
    }
}
