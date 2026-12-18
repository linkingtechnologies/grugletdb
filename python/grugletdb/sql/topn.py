"""Bounded stable max-heap: root is the worst retained row (port of src/Sql/TopN.php)."""
import functools

from . import values
from .values import SqlError


class TopN:
    def __init__(self, capacity, orders):
        self.capacity = capacity
        self.orders = orders
        self.heap = []
        self.bytes = 0
        self.ordinal = 0

    def compare(self, a, b):
        for i, o in enumerate(self.orders):
            c = values.compare(a[1][i], b[1][i])
            if c != 0:
                return c * o[2]
        return (a[2] > b[2]) - (a[2] < b[2])

    def add(self, row, keys, bytes_):
        entry = [row, keys, self.ordinal, bytes_]
        self.ordinal += 1
        heap = self.heap
        n = len(heap)
        if n == self.capacity:
            if self.compare(entry, heap[0]) >= 0:
                return
            self.bytes += bytes_ - heap[0][3]
            heap[0] = entry
            i = 0
            while 2 * i + 1 < n:
                l = 2 * i + 1
                r = l + 1
                worst = r if r < n and self.compare(heap[r], heap[l]) > 0 else l
                if self.compare(heap[i], heap[worst]) >= 0:
                    break
                heap[i], heap[worst] = heap[worst], heap[i]
                i = worst
        else:
            self.bytes += bytes_
            heap.append(entry)
            i = n
            while i > 0:
                p = (i - 1) // 2
                if self.compare(heap[p], heap[i]) >= 0:
                    break
                heap[i], heap[p] = heap[p], heap[i]
                i = p
        if self.bytes > 33554432:
            raise SqlError('SELECT result memory budget')

    def sorted(self):
        self.heap.sort(key=functools.cmp_to_key(self.compare))
        return self.heap
