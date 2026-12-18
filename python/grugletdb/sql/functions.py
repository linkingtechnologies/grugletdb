"""Closed native function metadata (port of src/Sql/FunctionRegistry.php)."""

SCALARS = {
    'coalesce': (2, 127), 'ifnull': (2, 2), 'nullif': (2, 2), 'typeof': (1, 1), 'length': (1, 1), 'lower': (1, 1),
    'upper': (1, 1), 'abs': (1, 1), 'round': (1, 2), 'replace': (3, 3), 'hex': (1, 1), 'trim': (1, 2),
    'ltrim': (1, 2), 'rtrim': (1, 2), 'substr': (2, 3), 'substring': (2, 3), 'min': (2, 127), 'max': (2, 127),
    'instr': (2, 2), 'concat': (1, 127), 'printf': (0, 127), 'format': (0, 127), 'iif': (3, 3), 'quote': (1, 1),
    'char': (0, 127), 'unicode': (1, 1), 'zeroblob': (1, 1), 'random': (0, 0), 'randomblob': (1, 1),
    'last_insert_rowid': (0, 0), 'changes': (0, 0), 'total_changes': (0, 0), 'sqlite_version': (0, 0),
    'likely': (1, 1), 'unlikely': (1, 1), 'likelihood': (2, 2), 'glob': (2, 2), 'like': (2, 3), 'date': (0, 127),
    'time': (0, 127), 'datetime': (0, 127), 'julianday': (0, 127), 'unixepoch': (0, 127), 'strftime': (1, 127),
    'current_timestamp': (0, 0), 'current_date': (0, 0), 'current_time': (0, 0), 'sign': (1, 1), 'ceil': (1, 1),
    'ceiling': (1, 1), 'floor': (1, 1), 'trunc': (1, 1), 'sqrt': (1, 1), 'exp': (1, 1), 'ln': (1, 1), 'log': (1, 2),
    'log10': (1, 1), 'log2': (1, 1), 'pow': (2, 2), 'power': (2, 2), 'mod': (2, 2), 'pi': (0, 0), 'sin': (1, 1),
    'cos': (1, 1), 'tan': (1, 1), 'asin': (1, 1), 'acos': (1, 1), 'atan': (1, 1), 'atan2': (2, 2), 'sinh': (1, 1),
    'cosh': (1, 1), 'tanh': (1, 1), 'degrees': (1, 1), 'radians': (1, 1),
}
AGGREGATES = ('count', 'sum', 'total', 'avg', 'min', 'max', 'group_concat')
