# Hark Dec 23 acceptance checklist (as Eli, direct sign-in — Joseph-gated, after merge/deploy decisions)

Branch fix/hark-confirmed-dec23. Do not run against live data without Joseph go-ahead.

1. Requirement with Town blank/"All": Run matcher returns grouped Matches/Near misses/Excluded, no town dead-end.
2. Requirement "Bergen, Passaic, Essex, Morris counties NJ": all four counties parse; matcher runs.
3. Create Property + Create Requirement (incl. quick-create): Deal Type dropdown visible, asterisk, inline error when blank.
   Edit a legacy record with blank Deal Type: unrelated edit saves without forcing Deal Type.
4. Company page: Properties panel. Requirement page: Showings panel. Opportunity page: Working Notes + Showings (not "Showing history").
5. 173 Fieldcrest Ave People panel includes Wayne (via showing/opportunity).
6. Opportunity History panel shows stage moves.
7. Assist: "How many properties are available?", "How many available warehouses in Edison?",
   "Count of available properties in Bergen County" return counts with basis;
   requirement match count equals matcher count for same requirement.
8. Create contact inline from requirement: inherits Company, appears in Company Contacts.
9. Property with street in DB: street shows in detail without "Show missing fields".
10. Quick Log status suggestion: "Change Property status" starts unchecked; saving unchecked changes no status.
11. Property "..." menu: Run matcher + Create Opportunity. Stage labels Unqualified/New/Qualified (no "Leads").
    Board Move-to-stage + drag offer every stage; Lost movable both ways; Closed/Won terminal.
    #Workspace redirects to EliWorkspace. Labels: "Stay within budget", "What's missing".
12. 21 Constitution Ave: open, reload, every tab, "..." menu — no red toast.
    Click property-name heading ("Click to refresh") repeatedly — refreshes cleanly, no toast, no collapsed panels.
    Property Run matcher: grouped Matches/Near misses/Excluded with counts/reasons, clickable requirements,
    Create Opportunity prefilled with duplicate guard and clean cancel. No "Matching Requests" panel/button anywhere.
    Requirement page: no "Matching Properties" panel/button; requirement Run matcher unchanged.
13. Desktop + 390px screenshots: requirement/matcher, property + property-mode matcher, create forms, new panels.
