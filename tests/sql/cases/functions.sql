-- scalar functions, COLLATE
SELECT instr('hello world','o'), instr('hello','z'), instr('','a'), instr('abc',''), instr(NULL,'a'), instr('a',NULL)
SELECT instr('héllo','l'), instr(12345,34), instr(x'0102',x'02')
SELECT printf('%d', 42), printf('%5d|%-5d|%05d', 42, 42, 42), printf('%s-%s', 'a', 'b')
SELECT printf('%.2f', 3.14159), printf('%8.3f', 2.5), printf('%e', 12345.678), printf('%g', 0.0001), printf('%g', 1e20)
SELECT printf('%x', 255), printf('%X', 255), printf('%o', 8), printf('%c', 65), printf('%%')
SELECT printf('%q', 'it''s'), printf('%Q', 'it''s'), printf('%Q', NULL), printf('%w', 'a"b')
SELECT printf('%d', '12abc'), printf('%d', 3.9), printf('%s', 5), printf('%s', 2.5), printf('%s', NULL)
SELECT printf('%5s|%-5s|%.2s', 'ab', 'ab', 'abcdef'), printf('%*d', 5, 42), printf('%+d', 5), printf('% d', 5)
SELECT printf('no args'), printf('%d'), printf('%s %s', 'x')
SELECT printf('%lld', 9223372036854775807), printf('%i', 7), printf('%,d', 1234567)
SELECT printf(NULL), printf('%d', NULL), printf('%z', 1)
SELECT format('%d-%s', 1, 'a')
SELECT upper('abc'), lower('ABC'), length('héllo'), length(x'0102'), length(NULL), length(123)
SELECT substr('hello', 2), substr('hello', 2, 3), substr('hello', -3), substr('hello', -3, 2), substr('hello', 0), substr('hello', 10), substr('hello', 2, -1), substr('hello', 0, 2)
SELECT substring('hello', 2, 3)
SELECT trim('  a  '), ltrim('  a  '), rtrim('  a  '), trim('xxaxx', 'x'), ltrim('xxaxx', 'x'), rtrim('xxaxx', 'xa')
SELECT replace('banana', 'an', 'AN'), replace('abc', '', 'x'), replace(NULL, 'a', 'b'), replace('abc', 'b', NULL)
SELECT abs(-5), abs(-2.5), abs(NULL), abs('x'), abs('-3')
SELECT round(2.5), round(3.5), round(-2.5), round(2.567, 2), round(2.5, 0), round(1234.5678, -2), round(NULL), round('3.7')
SELECT coalesce(NULL, NULL, 3), ifnull(NULL, 'x'), nullif(1, 1), nullif(1, 2), nullif('a', 'A')
SELECT iif(1, 'y', 'n'), iif(0, 'y', 'n'), iif(NULL, 'y', 'n')
SELECT typeof(1), typeof(1.5), typeof('a'), typeof(NULL), typeof(x'00'), typeof(1 + 1.0), typeof('1' + 1), typeof(1 || 1)
SELECT hex('abc'), hex(255), hex(x'00ff'), hex(NULL)
@reference-only SELECT unhex('616263')
SELECT quote('it''s'), quote(1), quote(1.5), quote(NULL), quote(x'ab')
SELECT char(72, 105), unicode('A'), unicode('€'), unicode('')
SELECT char(48), char(48, 49), char(233, 8364, 128512), char(), unicode(char(128512)), unicode(char(2047)), instr('àbécd', 'é'), instr('€€x', 'x')
SELECT zeroblob(3), length(zeroblob(4)), typeof(zeroblob(2))
SELECT lower(NULL), upper(1), length(''), min(1, 2, 3), max(1, 'a', 2.5), min('b', 'a'), max(NULL, 1), min(1, NULL)
SELECT sign(-3), sign(0), sign(2.5), sign('x'), sign(NULL)
SELECT 7 / 2, 7.0 / 2, -7 / 2, 7 % 3, -7 % 3, 7 % -3, 7 / 0, 7 % 0, 7.5 % 2
SELECT 1 << 3, 256 >> 2, 5 & 3, 5 | 3, ~5, -(-3)
SELECT 'a' || 'b' || 1 || 2.5 || NULL
SELECT 1 = 1.0, '1' = 1, 'a' < 'B', 'a' = 'A', NULL = NULL, NULL IS NULL, 1 IS NOT NULL
SELECT 'abc' LIKE 'ABC', 'abc' LIKE 'a%', 'abc' LIKE 'a_c', 'a%c' LIKE 'a\%c' ESCAPE '\', 'abc' GLOB 'a*', 'abc' GLOB 'A*', 'abc' NOT LIKE 'x%'
SELECT 5 BETWEEN 1 AND 10, 5 NOT BETWEEN 1 AND 4, 'b' BETWEEN 'a' AND 'c', NULL BETWEEN 1 AND 2
SELECT 3 IN (1, 2, 3), 3 NOT IN (1, 2), NULL IN (1, 2), 3 IN (1, NULL), 3 NOT IN (1, NULL), 3 IN ()
SELECT CAST('12abc' AS INTEGER), CAST('abc' AS INTEGER), CAST(3.9 AS INTEGER), CAST(-3.9 AS INTEGER), CAST('1e2' AS INTEGER), CAST('1e2' AS REAL), CAST(5 AS TEXT), CAST(x'41' AS TEXT), CAST('A' AS BLOB), CAST(NULL AS INTEGER), CAST('  12  ' AS INTEGER), CAST(1.5 AS TEXT)
SELECT CAST('9223372036854775808' AS INTEGER), CAST(9.3e18 AS INTEGER), CAST('0x10' AS INTEGER), CAST('-0' AS REAL)
SELECT 9223372036854775807 + 1, -9223372036854775808 - 1, 9223372036854775807 * 2, abs(-9223372036854775807)
SELECT random() IS NOT NULL, typeof(random()), abs(random()) >= 0
SELECT length(randomblob(8)), typeof(randomblob(4))
SELECT last_insert_rowid() >= 0, changes() >= 0
SELECT 'b' COLLATE NOCASE = 'B', 'a' COLLATE NOCASE < 'B', 'a' COLLATE BINARY < 'B', 'a' COLLATE RTRIM = 'a  ', 'A' COLLATE NOCASE IN ('a')
SELECT 'abc' COLLATE NOCASE LIKE 'ABC', 'é' COLLATE NOCASE = 'É'
SELECT 'x' COLLATE NOPE
CREATE TABLE w(id INTEGER PRIMARY KEY, n TEXT COLLATE NOCASE, b TEXT, r TEXT COLLATE RTRIM)
INSERT INTO w VALUES(1,'Apple','Apple','a'),(2,'banana','banana','b '),(3,'Cherry','Cherry','c'),(4,'apple','apple','a  ')
SELECT id FROM w WHERE n = 'APPLE' ORDER BY id
SELECT id FROM w WHERE b = 'APPLE' ORDER BY id
SELECT id FROM w WHERE b = 'APPLE' COLLATE NOCASE ORDER BY id
SELECT id FROM w ORDER BY n, id
SELECT id FROM w ORDER BY b, id
SELECT id FROM w ORDER BY b COLLATE NOCASE, id
SELECT id FROM w ORDER BY n COLLATE BINARY, id
SELECT id FROM w WHERE n < 'b' ORDER BY id
SELECT id FROM w WHERE r = 'a' ORDER BY id
SELECT DISTINCT n FROM w ORDER BY n
SELECT n, count(*) FROM w GROUP BY n ORDER BY n
SELECT b, count(*) FROM w GROUP BY b COLLATE NOCASE ORDER BY 1
SELECT max(n), min(n), max(b), min(b) FROM w
SELECT id FROM w WHERE n IN ('APPLE', 'cherry') ORDER BY id
SELECT id FROM w WHERE n LIKE 'a%' ORDER BY id
SELECT id FROM w WHERE n BETWEEN 'APPLE' AND 'banana' ORDER BY id
SELECT n FROM w UNION SELECT b FROM w ORDER BY 1
CREATE INDEX w_n ON w(n)
SELECT id FROM w WHERE n = 'CHERRY'
CREATE UNIQUE INDEX w_u ON w(n)
CREATE TABLE w2(k TEXT UNIQUE COLLATE NOCASE)
INSERT INTO w2 VALUES('a')
INSERT INTO w2 VALUES('A')
CREATE INDEX w_c ON w(b COLLATE NOCASE)
SELECT id FROM w WHERE b = 'apple' COLLATE NOCASE ORDER BY id
