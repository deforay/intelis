"""Run a bash script on a real terminal and type at its questions.

usage: type-at-prompt.py <script> <question> <answer> [<question> <answer> ...]

Each answer is typed when its question appears, "\\r" for enter and "\\x03" for
Ctrl+C. Prints what the terminal showed, then "exit=<status>".
"""
import fcntl
import os
import pty
import select
import signal
import struct
import sys
import termios
import time

script, steps = sys.argv[1], sys.argv[2:]
pid, terminal = pty.fork()
if pid == 0:
    # A new terminal has no size, and gum draws nothing on one.
    fcntl.ioctl(0, termios.TIOCSWINSZ, struct.pack("HHHH", 40, 120, 0, 0))
    os.execvp("bash", ["bash", script])

shown, seen, deadline = b"", 0, time.time() + 20
while time.time() < deadline:
    if select.select([terminal], [], [], 0.2)[0]:
        try:
            chunk = os.read(terminal, 4096)
        except OSError:
            break
        if not chunk:
            break
        shown += chunk
    if steps:
        at = shown.find(steps[0].encode(), seen)
        if at >= 0:
            seen = at + len(steps[0].encode())
            os.write(terminal, steps[1].encode().decode("unicode_escape").encode())
            steps = steps[2:]
else:
    os.kill(pid, signal.SIGKILL)
    shown += b"\nTIMED OUT"

status = os.waitpid(pid, 0)[1]
sys.stdout.write(shown.decode(errors="replace").replace("\r\n", "\n"))
print("\nexit=%d" % (os.WEXITSTATUS(status) if os.WIFEXITED(status) else 128 + os.WTERMSIG(status)))
