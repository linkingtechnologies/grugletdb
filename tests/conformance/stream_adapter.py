# SPDX-License-Identifier: LGPL-3.0-only
"""Persistent JSON-lines adapter with bounded request and suite deadlines."""
import json
import queue
import subprocess
import threading
import time
import tempfile


class Deadline(TimeoutError):
    def __init__(self, scope):
        self.scope = scope
        super().__init__(scope + ' deadline exceeded')


class Stream:
    def __init__(self, command, query_timeout, suite_timeout):
        self.command = command
        self.query_timeout = query_timeout
        self.suite_timeout = suite_timeout

    def __enter__(self):
        self.stderr = tempfile.TemporaryFile()
        try:
            self.process = subprocess.Popen(self.command, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                            stderr=self.stderr, text=True, encoding='utf-8', bufsize=1)
        except BaseException:
            self.stderr.close()
            raise
        self.deadline = time.monotonic() + self.suite_timeout
        self.responses = queue.Queue()
        self.requests = queue.Queue()

        def read():
            try:
                for line in self.process.stdout:
                    self.responses.put(line)
            finally:
                self.responses.put(None)

        def write():
            while True:
                request = self.requests.get()
                if request is None:
                    return
                try:
                    self.process.stdin.write(request + '\n')
                    self.process.stdin.flush()
                except (OSError, ValueError):
                    self.responses.put(None)
                    return

        self.reader = threading.Thread(target=read, daemon=True)
        self.writer = threading.Thread(target=write, daemon=True)
        self.reader.start()
        self.writer.start()
        return self

    def execute(self, sql):
        remaining = self.deadline - time.monotonic()
        if remaining <= 0:
            raise Deadline('suite')
        start = time.monotonic()
        self.requests.put(json.dumps(sql))
        try:
            line = self.responses.get(timeout=min(remaining, self.query_timeout))
        except queue.Empty:
            raise Deadline('suite' if remaining <= self.query_timeout else 'query') from None
        if line is None:
            raise RuntimeError('adapter terminated before returning an outcome')
        result = json.loads(line)
        if not isinstance(result, dict) or ('error' not in result and not (
                isinstance(result.get('rows'), list) and isinstance(result.get('columns'), list))):
            raise ValueError('invalid adapter outcome')
        return result, time.monotonic() - start

    def __exit__(self, *exc):
        self.requests.put(None)
        if self.process.poll() is None:
            self.process.kill()
        self.process.wait()
        self.reader.join(timeout=2)
        self.writer.join(timeout=2)
        self.process.stdin.close()
        self.process.stdout.close()
        self.stderr.close()
