# SPDX-License-Identifier: LGPL-3.0-only
"""The few things the process tests need that are spelled differently on Windows."""
import os
import threading

# Return code of a child ended by Popen.kill(): SIGKILL, or TerminateProcess(1) on Windows.
KILLED = 1 if os.name == 'nt' else -9


def line(process, seconds=10):
    """The next line of a child's output, stripped. None if none arrived in time, '' at the end of the output.

    select() takes only sockets on Windows, so a thread does the waiting. A thread that timed out stays on the pipe
    until the test ends the child, which the callers do before they give up.
    """
    received = []
    reader = threading.Thread(target=lambda: received.append(process.stdout.readline()), daemon=True)
    reader.start()
    reader.join(seconds)
    if not received:
        return None
    text = received[0]
    return (text.decode() if isinstance(text, bytes) else text).strip()


def lock(handle, wait=False):
    """Take an exclusive lock on an open file that conflicts with PHP's flock(). False if somebody else holds it."""
    if os.name == 'nt':
        import msvcrt
        handle.seek(0)
        try:
            msvcrt.locking(handle.fileno(), msvcrt.LK_LOCK if wait else msvcrt.LK_NBLCK, 1)
        except OSError:
            return False
    else:
        import fcntl
        try:
            fcntl.flock(handle, fcntl.LOCK_EX if wait else fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return False
    return True


def unlock(handle):
    if os.name == 'nt':
        import msvcrt
        handle.seek(0)
        msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)
    else:
        import fcntl
        fcntl.flock(handle, fcntl.LOCK_UN)
