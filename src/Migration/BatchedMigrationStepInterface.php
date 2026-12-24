<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Migration;

\defined( 'ABSPATH' ) || exit;

/**
 * A migration step that does its work in batches, each run from the migration runner's scheduled callback.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
interface BatchedMigrationStepInterface {
	/**
	 * Processes one batch of about one or two seconds after the last id that is done, and returns the new last id, or null when nothing is left.
	 *
	 * The runner keeps the step's position between batches. A position is the last id done, never a page number, because a record deleted between two batches moves the later ones up, and the next page would then skip one. A batch that has to run again from the same position, as when a lock it needs is busy, returns the id it was given. A batch converges from any partial state and never depends on the current user, because it runs in background requests and runs again from the same id after an interruption.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   int $last_id The last id that is done, or 0 at the start.
	 *
	 * @return  int|null
	 */
	public function process_batch( int $last_id ): ?int;
}
