# Instructions for Claude

1. **At the start of every session, read `PROJECT_TRACKER.md`** (repo root). It has the project state, repo map,
   features, backlog, rules, skills and session log. Then read `HANDOFF.md` for detailed rules and owner decisions.
2. **At the end of every session (or after any meaningful piece of work), update `PROJECT_TRACKER.md`:**
   - add a dated entry at the top of §9 Session log (what was done, what is left, main files);
   - update §0, §3 and §4 if the state, features or backlog changed;
   - add any new skill, plugin or tool you used to §7;
   - update "Last updated".
   Keep `HANDOFF.md` up to date as before when rules or setup change. Commit the tracker with the work it describes.
3. Follow the rules in `PROJECT_TRACKER.md` §5. Never write secrets (passwords, `.env` values, signing keys) into these
   files.
