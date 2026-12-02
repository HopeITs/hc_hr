<?php

return [
    'title' => 'Automatic selection',
    'reason' => 'Automatically selected based on the interview ranking: :green_count green indicators, :red_count red indicators, and no general red indicator.',
    'round_reason' => 'Automatically selected on the highest average of green indicators per reviewer in the latest tie-break round: :green_count green indicators, :red_count red indicators, :reviewer_count reviewers, and no general red indicator.',
    'selected' => 'The system selected a candidate for this vacancy.',
    'tie' => 'These candidates tied for the remaining seats: :names. Schedule another interview for each of them. A third reviewer is optional.',
    'ineligible' => 'All interviewed candidates had a general red indicator. The seats remain open.',
    'tie_unresolved' => 'These candidates are still tied after the repeat interviews: :names. Schedule another interview for each of them.',
    'round_ineligible' => 'The repeat interviews produced no eligible candidate with scored indicators. The remaining seats are still open.',
    'panel_required' => 'The tie-break interview requires two eligible reviewers. A third reviewer is optional.',
    'panel_pending' => 'All panel members must submit their evaluation before the tie-break evaluations can be closed.',
    'tied_candidates_only' => 'Only candidates tied for a remaining seat can be scheduled in this round.',
    'revised' => 'An evaluation was revised after automatic selection. Review the application and the recorded decision.',
];
