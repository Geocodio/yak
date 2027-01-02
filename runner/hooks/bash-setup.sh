# The CLI gives a command that has a heredoc or a redirect a stdin that never sends anything and never closes, so a
# program in it that waits for input, such as an interactive shell or a prompt, hangs until its time limit. With /dev/null
# it reads end of input and goes on. Pipes, heredocs and redirects in the command still read what they name.
exec < /dev/null

# The keys that a person shared with this thread. Yak rewrites the file when one is shared or removed, so each command has
# the ones of that moment.
if [ -r /run/yak-secrets/env ]; then . /run/yak-secrets/env; fi
