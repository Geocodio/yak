package teleport

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"sort"
	"strings"
	"time"

	"github.com/geocodio/yak/cli/internal/api"
	"github.com/geocodio/yak/cli/internal/clash"
	"github.com/geocodio/yak/cli/internal/config"
	"github.com/geocodio/yak/cli/internal/gitx"
	"github.com/geocodio/yak/cli/internal/session"
)

const (
	// agentsProtocol is the first protocol in which Yak continues subagents and rebuilds their worktrees.
	agentsProtocol = 2
	pausePoll      = time.Second
	// maxPausePolls gives a subagent 2 minutes to finish the step it is in.
	maxPausePolls = 120
	// maxSettlePolls is how long Claude Code gets to write the last lines of a subagent and remove an unchanged worktree.
	maxSettlePolls = 20
	// unknownStartWindow is how far back a subagent counts as running when Claude Code does not say when it started.
	unknownStartWindow = 10 * time.Minute
	worktreeRefPrefix  = "refs/yak/worktrees/"
	dropRefsTimeout    = 30 * time.Second
)

// agentMove is what a teleport up does with the subagents of the session.
type agentMove struct {
	// paused have work left; Claude continues them on Yak.
	paused []session.Agent
	// others are the subagents that ended, whose worktrees can still hold work.
	others    []session.Agent
	worktrees []api.MovedWorktree
	// stayed are the worktrees of ended subagents that could not move.
	stayed []string
	// left are the paused subagents that cannot move, because their worktree cannot.
	left []string
}

// pauseAgents stops every running subagent at its next step and waits until all have stopped, so the files and
// transcripts that travel are complete. Nothing is sent or committed before it returns. The caller lifts the pause
// with config.Unpause, also after an error.
func pauseAgents(ctx context.Context, d Deps, in UpInput, sid, projectDir string) (*agentMove, error) {
	claudeConfigDir := filepath.Dir(filepath.Dir(projectDir))
	liveSince := session.LiveSince(claudeConfigDir, sid, d.isAlive)
	if liveSince.IsZero() && in.InSession {
		liveSince = d.Now().Add(-unknownStartWindow)
	}
	agents, workflows := session.ReadAgents(projectDir, sid, liveSince)
	if len(workflows) > 0 {
		return nil, &Refusal{Kind: "workflow_running", Detail: "a workflow is still running and cannot continue on Yak, so nothing was moved. Wait until it finishes, or stop it, and run yak teleport again", Paths: workflows}
	}
	move, running := sortAgents(agents)
	if len(running)+len(move.paused) > 0 && d.Protocol < agentsProtocol {
		return nil, &Refusal{Kind: "agents_running", Detail: "this Yak is too old to continue subagents, so nothing was moved. Wait until they finish and run yak teleport again", Paths: labels(append(running, move.paused...))}
	}
	if len(running) == 0 {
		return move, nil
	}

	if err := config.Pause(d.ConfigDir, sid, os.Getpid()); err != nil {
		return nil, userErrorf(err, "Could not pause the running subagents, so nothing was moved: %v", err)
	}
	stopping := running
	said := map[string]bool{}
	sayPaused := func() {
		for _, a := range move.paused {
			if slices.ContainsFunc(stopping, a.Is) && !said[a.ID] {
				said[a.ID] = true
				d.say("✓ Paused %s", a.Label())
			}
		}
	}
	d.say("Pausing %d %s...", len(running), plural(len(running), "subagent", "subagents"))
	for polls := 0; ; polls++ {
		agents, _ = session.ReadAgents(projectDir, sid, liveSince)
		move, running = sortAgents(agents)
		sayPaused()
		if len(running) == 0 {
			break
		}
		if polls >= maxPausePolls {
			var lines []string
			for _, a := range running {
				lines = append(lines, "  "+a.Label()+": "+truncate(firstNonEmpty(a.LastCall, "no step yet"), 100))
			}
			return move, userErrorf(nil, "%d %s still busy after 2 minutes, so nothing was moved:\n%s\nRun yak teleport again when that step is done.", len(running), plural(len(running), "subagent is", "subagents are"), strings.Join(lines, "\n"))
		}
		if err := d.sleep(ctx, pausePoll); err != nil {
			return move, err
		}
	}
	// Claude Code marks a subagent finished before its last lines are on disk and before it removes its worktree.
	isUnsettled := func(a session.Agent) bool {
		return slices.ContainsFunc(stopping, a.Is) && (!a.Paused && !a.HasAnswered || awaitsRemoval(a))
	}
	for polls := 0; polls < maxSettlePolls && slices.ContainsFunc(agents, isUnsettled); polls++ {
		if err := d.sleep(ctx, pausePoll); err != nil {
			return move, err
		}
		agents, _ = session.ReadAgents(projectDir, sid, liveSince)
		move, _ = sortAgents(agents)
	}
	sayPaused()
	for _, a := range stopping {
		if !said[a.ID] {
			d.say("✓ %s finished", a.Label())
		}
	}
	return move, nil
}

// awaitsRemoval is true while the worktree of a stopped subagent holds no work. Claude Code removes such a worktree
// a moment after it marks the subagent finished, and nothing tells when; halfway, it looks like deleted files.
func awaitsRemoval(a session.Agent) bool {
	if _, err := os.Stat(a.WorktreePath); a.WorktreePath == "" || err != nil {
		return false
	}
	// Without its .git file, git would answer for the checkout around it.
	if _, err := os.Stat(filepath.Join(a.WorktreePath, ".git")); err != nil {
		return true
	}
	worktree := gitx.Repo{Dir: a.WorktreePath}
	status, err := worktree.Run("status", "--porcelain")
	if err != nil {
		return true
	}
	for _, line := range strings.Split(status, "\n") {
		if line = strings.TrimSpace(line); line != "" && !strings.HasPrefix(line, "D ") {
			return false
		}
	}
	branch, _, _ := worktree.CurrentBranch()
	own, err := worktree.Run("rev-list", "--count", "HEAD", "--not", "--exclude="+branch, "--branches", "--remotes")
	return err != nil || strings.TrimSpace(own) == "0"
}

func sortAgents(agents []session.Agent) (move *agentMove, running []session.Agent) {
	move = &agentMove{}
	for _, a := range agents {
		switch {
		case a.Running:
			running = append(running, a)
		case a.Paused:
			move.paused = append(move.paused, a)
		default:
			move.others = append(move.others, a)
		}
	}
	return move, running
}

// explainPause tells a person whose teleport stopped halfway how to go on without Yak.
func (m *agentMove) explainPause(d Deps) {
	if m != nil && len(m.paused) > 0 {
		d.say("%d %s paused: %s. Run yak teleport again to retry, or ask Claude to continue them here.", len(m.paused), plural(len(m.paused), "subagent is", "subagents are"), strings.Join(labels(m.paused), ", "))
	}
}

// commitWorktrees commits the work in every worktree of a subagent, so it can travel like the branch does. The
// worktree of a paused subagent must travel; one of a finished subagent stays here when it cannot.
func (m *agentMove) commitWorktrees(d Deps, repo gitx.Repo, opts PrepareOptions) error {
	if d.Protocol < agentsProtocol {
		return nil
	}
	seen := map[string]bool{}
	add := func(a session.Agent, isPaused bool) error {
		if a.WorktreePath == "" || seen[a.WorktreePath] {
			return nil
		}
		seen[a.WorktreePath] = true
		refuse := func(why string) error {
			if !isPaused {
				if _, err := os.Stat(a.WorktreePath); err == nil {
					m.stayed = append(m.stayed, a.WorktreePath+" ("+why+")")
				}
				return nil
			}
			return &Refusal{Kind: "agent_worktree", Detail: "the worktree of the subagent " + a.Label() + " cannot move: " + why, Paths: []string{a.WorktreePath}}
		}
		rel, ok := insideRepo(repo.Dir, a.WorktreePath)
		if !ok {
			return refuse("it is no git worktree inside this checkout")
		}
		worktree := gitx.Repo{Dir: a.WorktreePath}
		prepared, err := PrepareUp(d.Prompter, worktree, opts)
		if err != nil {
			return refuse(err.Error())
		}
		if !isPaused {
			if isMerged, err := repo.IsAncestor(prepared.Head, "HEAD"); err == nil && isMerged {
				return nil
			}
		}
		if prepared.WIPCommit != "" {
			sayCommitted(d, worktree, prepared.WIPCommit)
		}
		m.worktrees = append(m.worktrees, api.MovedWorktree{Path: rel, Branch: prepared.Branch, HeadSHA: prepared.Head})
		return nil
	}
	for i, a := range m.paused {
		if _, err := os.Stat(a.WorktreePath); a.WorktreePath != "" && os.IsNotExist(err) {
			// Somebody deleted it after an earlier run paused the subagent.
			m.paused[i].WorktreeRemoved = true
			continue
		}
		if err := add(a, true); err != nil {
			return err
		}
	}
	for _, a := range m.others {
		_ = add(a, false)
	}
	// An outer worktree is rebuilt before one that lies inside it.
	sort.Slice(m.worktrees, func(i, j int) bool { return m.worktrees[i].Path < m.worktrees[j].Path })
	return nil
}

// leaveWorktrees keeps every worktree on this computer, and with it the paused subagents that work in one.
func (m *agentMove) leaveWorktrees() {
	const why = " (the thread does not work in this repo)"
	for _, w := range m.worktrees {
		m.stayed = append(m.stayed, w.Path+why)
	}
	m.worktrees = nil
	m.paused = slices.DeleteFunc(m.paused, func(a session.Agent) bool {
		if a.WorktreePath != "" {
			m.left = append(m.left, a.Label())
		}
		return a.WorktreePath != ""
	})
}

// insideRepo returns the slash path of a git worktree below root. Both can be reached through a symlink.
func insideRepo(root, path string) (string, bool) {
	if _, err := os.Stat(filepath.Join(path, ".git")); err != nil {
		return "", false
	}
	realRoot, err := filepath.EvalSymlinks(root)
	if err != nil {
		return "", false
	}
	realPath, err := filepath.EvalSymlinks(path)
	if err != nil {
		return "", false
	}
	rel, err := filepath.Rel(realRoot, realPath)
	if err != nil || rel == "." || rel == ".." || strings.HasPrefix(rel, ".."+string(filepath.Separator)) {
		return "", false
	}
	return filepath.ToSlash(rel), true
}

// worktreeRefs are the refspecs that carry the worktrees. The refs lie outside refs/heads, so no branch shows up on
// GitHub and no CI runs. They only bridge the move: dropWorktreeRefs removes them once Yak has the thread.
func (m *agentMove) worktreeRefs() []string {
	var refs []string
	for _, w := range m.worktrees {
		refs = append(refs, "+"+w.HeadSHA+":"+worktreeRefPrefix+w.Branch)
	}
	return refs
}

// dropWorktreeRefs removes the refs once Yak no longer needs them. While Yak may still fetch them, or when removing
// them fails, it names them, because GitHub shows them nowhere.
func (m *agentMove) dropWorktreeRefs(ctx context.Context, d Deps, repo gitx.Repo, remote, teleportID string) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), dropRefsTimeout)
	defer cancel()
	var refs []string
	args := []string{"push", "--quiet", remote}
	for _, w := range m.worktrees {
		refs = append(refs, worktreeRefPrefix+w.Branch)
		// Forced, so a ref that a failed push never made does not keep the others from being removed.
		args = append(args, "+:"+worktreeRefPrefix+w.Branch)
	}
	var now api.Teleport
	if err := d.API.Do(ctx, "GET", "/teleports/"+teleportID, nil, &now); err != nil || now.State == "preparing" {
		d.say("! Yak may still need the work of the subagent worktrees, so it stays on GitHub outside the branches: %s. Once Yak has the thread, remove it with git push %s --delete <ref>.", strings.Join(refs, ", "), remote)
		return
	}
	if _, err := repo.RunNetwork(ctx, args...); err != nil {
		d.say("! Could not remove the work of the subagent worktrees from GitHub, where it lies outside the branches: %s. Remove it with git push %s --delete <ref>.", strings.Join(refs, ", "), remote)
	}
}

func (m *agentMove) moved() []api.MovedAgent {
	var moved []api.MovedAgent
	for _, a := range m.paused {
		moved = append(moved, api.MovedAgent{ID: a.ID, Description: truncate(a.Description, 300), Restart: a.WorktreeRemoved})
	}
	return moved
}

// report prints which subagents and worktrees moved, and which checkouts inside this one did not.
func (m *agentMove) report(d Deps, checkouts []string, turnStarted *bool) {
	if n := len(m.paused); n > 0 {
		if turnStarted != nil && *turnStarted {
			d.say("%d %s moved. Claude continues %s on Yak:", n, plural(n, "subagent", "subagents"), plural(n, "it", "them"))
		} else {
			d.say("! %d %s moved, but Yak did not confirm that Claude started. If the thread shows no turn, send a message there and Claude continues %s:", n, plural(n, "subagent", "subagents"), plural(n, "it", "them"))
		}
		for _, a := range m.paused {
			if a.WorktreeRemoved {
				d.say("  %s (starts again, in a new worktree)", a.Label())
				continue
			}
			d.say("  %s", a.Label())
		}
	}
	if len(m.left) > 0 {
		d.say("! Not moved, because the thread does not work in the repo of their worktrees: %s", strings.Join(m.left, ", "))
	}
	moved := map[string]bool{}
	if len(m.worktrees) > 0 {
		d.say("Moved the subagent %s:", plural(len(m.worktrees), "worktree", "worktrees"))
		for _, w := range m.worktrees {
			moved[w.Path] = true
			d.say("  %s", w.Path)
		}
	}
	for _, dir := range checkouts {
		if !moved[dir] && !slices.ContainsFunc(m.stayed, func(s string) bool { return strings.Contains(s, dir) }) {
			m.stayed = append(m.stayed, dir+" (a git checkout of its own)")
		}
	}
	if len(m.stayed) > 0 {
		d.say("! Not uploaded, still on this computer:\n  %s", strings.Join(m.stayed, "\n  "))
	}
}

// bringWorktreesBack moves the subagent worktrees of this checkout forward to the work Yak did in them. It never
// merges or creates one; for work that does not fit it names the branch on GitHub.
func bringWorktreesBack(ctx context.Context, d Deps, repo gitx.Repo, remote string, worktrees []api.SavedWorktree) {
	for _, w := range worktrees {
		if _, err := repo.Run("cat-file", "-e", w.HeadSHA+"^{commit}"); err != nil && w.SavedBranch != "" {
			// A failed fetch shows below as a head that cannot be merged.
			_ = d.working("Fetching "+w.SavedBranch, func() error {
				return d.gitNetwork(ctx, repo, "fetch", "--quiet", remote, "refs/heads/"+w.SavedBranch)
			})
		}
		why := "it is not on this computer"
		if _, ok := insideRepo(repo.Dir, filepath.Join(repo.Dir, filepath.FromSlash(w.Path))); ok {
			local := gitx.Repo{Dir: filepath.Join(repo.Dir, filepath.FromSlash(w.Path)), Env: repo.Env}
			why = "it is on another branch here"
			if report, err := clash.Check(local, w.HeadSHA); err != nil || !report.Empty() {
				why = "this computer cannot hold its files"
			} else if branch, _, _ := local.CurrentBranch(); branch == w.Branch {
				before, _ := local.Head()
				if _, err := local.Run("merge", "--ff-only", "--quiet", w.HeadSHA); err == nil {
					if after, _ := local.Head(); after != before {
						d.say("Updated the subagent worktree %s", w.Path)
					}
					continue
				}
				why = "it has other changes here"
			}
		}
		if w.SavedBranch != "" {
			d.say("! The subagent worktree %s was not updated, because %s. Its work is on GitHub in the branch %s.", w.Path, why, w.SavedBranch)
		}
	}
}

func labels(agents []session.Agent) []string {
	var names []string
	for _, a := range agents {
		names = append(names, a.Label())
	}
	return names
}
