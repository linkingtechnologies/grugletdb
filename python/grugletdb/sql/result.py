"""Result of one statement (the Result class of src/Sql/Connection.php)."""


class Result:
    __slots__ = ('columns', 'rows', 'affected', 'plan', 'declared_types', 'collations', 'affinities', 'collated',
                 'position')

    def __init__(self, columns=None, rows=None, affected=0, plan='', declared_types=None, collations=None,
                 affinities=None, collated=None):
        self.columns = [] if columns is None else columns
        self.rows = [] if rows is None else rows
        self.affected = affected
        self.plan = plan
        self.declared_types = [] if declared_types is None else declared_types
        self.collations = [] if collations is None else collations
        self.affinities = [] if affinities is None else affinities
        # Output columns whose collating sequence was decided by a column or a COLLATE (BINARY included).
        self.collated = [] if collated is None else collated
        self.position = 0

    def fetch(self):
        if self.position < len(self.rows):
            self.position += 1
            return self.rows[self.position - 1]
        self.position += 1
        return False

    def fetch_assoc(self):
        r = self.fetch()
        return False if r is False else dict(zip(self.columns, r))

    def fetch_all(self):
        return self.rows
