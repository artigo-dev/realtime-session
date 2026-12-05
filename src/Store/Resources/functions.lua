#!lua name={library}

--[[
  The server side of RedisJsonSessionStore: one RedisJSON document per
  session, read and written at paths.

  RedisJsonSessionStore loads this as artigo_session_<hash>, the name put in
  place of every {library}; the hash is taken of the text below the first
  line, so a changed library is loaded under a new name beside the one before.

  Every key of a session carries the hash tag {sid}, and every key a function
  touches comes in KEYS, so the functions run on a Redis Cluster as they do
  on one server. Paths arrive as ready JSONPaths. A lock's Pub/Sub channel is
  no key: it is CHANNEL, the store's prefix, a colon and the SHA-1 of the
  lock's key, so it names neither the session nor the path, and an ACL rule
  can give each prefix its own channels.

  A caller that has seen the document of an id says so with a flag ('1'): it
  started on an existing session, so a document that is gone now was ended
  or expired, and no function creates it again for that caller.

  A reply is never nil or false at its top level, since the client takes a
  false reply for an error.
]]

-- Nothing but the redis table can be reached while a library loads: an older
-- server is refused by reading a variable that does not exist, which fails
-- the load with the variable's name in the error.
if redis.REDIS_VERSION_NUM < 0x080a00 then
  return artigo_session_needs_redis_8_10_or_later
end

local LIBRARY = '{library}'

local CHANNEL = 'artigo_session:released:'

-- The server's clock, so that every client stamps the same time.
local function now()
  return tonumber(redis.call('TIME')[1])
end

-- The prefix is the key up to its hash tag: neither the prefix nor an id
-- holds a brace.
local function channel(key)
  local tag = string.find(key, ':{', 1, true)

  return CHANNEL .. string.sub(key, 1, tag - 1) .. ':' .. redis.sha1hex(key)
end

-- Whether the session is over for the caller: the id carries the mark
-- (keys[2]), or the caller has seen the document (keys[1]) and it is gone.
local function gone(keys, seen)
  if redis.call('EXISTS', keys[2]) == 1 then
    return true
  end

  return seen == '1' and redis.call('EXISTS', keys[1]) == 0
end

-- JSON.SET answers nil when it wrote nothing: under a level that is missing
-- or no object, or past RedisJSON's nesting limit. That is an error, never a
-- write.
local function json_set(key, path, value)
  if not redis.call('JSON.SET', key, path, value) then
    error(redis.error_reply('ERR JSON.SET wrote nothing at ' .. path))
  end
end

-- The index, among KEYS[first..last], of the first lock another holder has,
-- or nil. tokens[i] is the token the caller took that lock with, '' when
-- none.
local function foreign_lock(keys, first, last, tokens)
  for i = first, last do
    local holder = redis.call('GET', keys[i])
    if holder and holder ~= tokens[i - first + 1] then
      return i - first + 1
    end
  end

  return nil
end

-- The index, among KEYS[first..last], of the first lock the caller sent a
-- token for and no longer holds: its time ran out, and another holder may
-- have written since. Nil when the caller holds every one it named.
local function lost_lock(keys, first, last, tokens)
  for i = first, last do
    local token = tokens[i - first + 1]
    if token ~= '' and redis.call('GET', keys[i]) ~= token then
      return i - first + 1
    end
  end

  return nil
end

-- Deletes the lock while it still holds the token and wakes its waiters; a
-- lock that expired and was taken by another holder stays.
local function release_own(key, token)
  if token ~= '' and redis.call('GET', key) == token then
    redis.call('DEL', key)
    redis.call('PUBLISH', channel(key), '1')

    return 1
  end

  return 0
end

-- The type at a JSONPath as JSON.TYPE names it, nil when nothing is there,
-- and for an object or a list the number of its entries.
local function shape(key, path)
  local types = redis.call('JSON.TYPE', key, path)
  if #types == 0 then
    return nil, nil
  end

  if types[1] == 'object' then
    return 'object', redis.call('JSON.OBJLEN', key, path)[1]
  end

  if types[1] == 'array' then
    return 'array', redis.call('JSON.ARRLEN', key, path)[1]
  end

  return types[1], nil
end

-- Checks the levels args[first..last] above a value before anything is
-- written. A level that is missing, or an empty list or object, becomes an
-- object, and every level below it is missing; an object with entries is
-- gone into. Answers the index, from 1, of the first level holding anything
-- else, or nil.
local function blocked_level(key, args, first, last)
  if redis.call('EXISTS', key) == 0 then
    return nil
  end

  for i = first, last do
    local found, size = shape(key, args[i])
    if not found or size == 0 then
      return nil
    end

    if found ~= 'object' then
      return i - first + 1
    end
  end

  return nil
end

-- Creates the document with its metadata when there is none, with its
-- lifetime in the same step, so no failure after it leaves a document that
-- never expires.
local function ensure_document(key, meta_key, lifetime)
  if redis.call('EXISTS', key) == 0 then
    local time = now()
    json_set(key, '$', '{' .. meta_key .. ':{"c":' .. time .. ',"u":' .. time .. '}}')
    redis.call('PEXPIRE', key, lifetime)
  end
end

-- Makes every level of args[first..last] an object; blocked_level() has
-- found each to be missing, empty or an object already.
local function ensure_parents(key, args, first, last)
  for i = first, last do
    local types = redis.call('JSON.TYPE', key, args[i])
    if #types == 0 or types[1] ~= 'object' then
      json_set(key, args[i], '{}')
    end
  end
end

--[[
  The write functions share one layout.

  KEYS: the document, its ended mark, then the locks of the path's scope: the
  whole session first, the path itself last.
  ARGV: force ('1' ignores other holders' locks), release ('1' gives back the
  caller's lock on exactly the path after the write), the lifetime in ms, the
  metadata key as a JSON string, seen ('1' when the caller has seen the
  document), one token per lock ('' for one the caller did not take), then
  the operation's own arguments.

  The session's end is checked first: a write to an ended id, or to a
  document the caller has seen and that is gone, is answered with {'ended'}
  at once, never waits for a lock and creates nothing. A lock of the scope
  the caller sent a token for and no longer holds is answered with {'lost',
  i}, forced or not, and nothing is written. A value in the way of the path
  is answered with {'conflict', level} before anything is written.
]]
local function guard(keys, args)
  local locks = #keys - 2
  local tokens = {}
  for i = 1, locks do
    tokens[i] = args[5 + i]
  end

  if gone(keys, args[5]) then
    if args[2] == '1' then
      release_own(keys[#keys], tokens[locks])
    end

    return {'ended'}, tokens, 6 + locks
  end

  local lost = lost_lock(keys, 3, #keys, tokens)
  if lost then
    return {'lost', lost}, tokens, 6 + locks
  end

  if args[1] ~= '1' then
    local index = foreign_lock(keys, 3, #keys, tokens)
    if index then
      return {'locked', index}, tokens, 6 + locks
    end
  end

  return nil, tokens, 6 + locks
end

-- Slides the lifetime and gives back the caller's lock on exactly the path,
-- in the same step as the write.
local function finish(keys, args, tokens, result)
  redis.call('PEXPIRE', keys[1], args[3])

  if args[2] == '1' then
    release_own(keys[#keys], tokens[#keys - 2])
  end

  return {'ok', result}
end

-- ARGV after the tokens: the value as JSON, then the JSONPath of every level
-- down to the value, the value's own last. Whatever is at the path itself is
-- replaced.
local function set(keys, args)
  local refused, tokens, first = guard(keys, args)
  if refused then
    return refused
  end

  local blocked = blocked_level(keys[1], args, first + 1, #args - 1)
  if blocked then
    return {'conflict', blocked}
  end

  ensure_document(keys[1], args[4], args[3])
  ensure_parents(keys[1], args, first + 1, #args - 1)
  json_set(keys[1], args[#args], args[first])

  return finish(keys, args, tokens, 1)
end

-- ARGV after the tokens: the JSONPath. Never creates the document.
local function remove(keys, args)
  local refused, tokens, first = guard(keys, args)
  if refused then
    return refused
  end

  local removed = redis.call('JSON.DEL', keys[1], args[first])

  return finish(keys, args, tokens, removed)
end

-- ARGV after the tokens: the JSONPath. Answers the value as JSON.GET gives
-- it for a "$" path: "[]" when there was none.
local function take(keys, args)
  local refused, tokens, first = guard(keys, args)
  if refused then
    return refused
  end

  local value = redis.call('JSON.GET', keys[1], args[first])
  if value then
    redis.call('JSON.DEL', keys[1], args[first])
  end

  return finish(keys, args, tokens, value or '[]')
end

-- ARGV after the tokens: the amount, then the JSONPaths as for set. A value
-- that is missing, or an empty list or object, starts from 0; any other value
-- that is no number is a conflict. A sum out of range is answered with
-- {'overflow', error} and leaves the number as it was.
local function increment(keys, args)
  local refused, tokens, first = guard(keys, args)
  if refused then
    return refused
  end

  local blocked = blocked_level(keys[1], args, first + 1, #args - 1)
  if blocked then
    return {'conflict', blocked}
  end

  local path = args[#args]
  local found, size = nil, nil

  if redis.call('EXISTS', keys[1]) == 1 then
    found, size = shape(keys[1], path)
    if found and size ~= 0 and found ~= 'integer' and found ~= 'number' then
      return {'conflict', #args - first}
    end
  end

  ensure_document(keys[1], args[4], args[3])
  ensure_parents(keys[1], args, first + 1, #args - 1)

  if found ~= 'integer' and found ~= 'number' then
    json_set(keys[1], path, '0')
  end

  -- an existing number is the only one that can leave the range, and then
  -- nothing was written before
  local result = redis.pcall('JSON.NUMINCRBY', keys[1], path, args[first])
  if type(result) == 'table' and result.err then
    return {'overflow', result.err}
  end

  return finish(keys, args, tokens, result)
end

-- ARGV after the tokens: the entry as JSON, the limit (0 keeps all), then the
-- JSONPaths as for set. A value that is missing, or an empty object, becomes
-- a list; a list is appended to; anything else is a conflict.
local function append(keys, args)
  local refused, tokens, first = guard(keys, args)
  if refused then
    return refused
  end

  local blocked = blocked_level(keys[1], args, first + 2, #args - 1)
  if blocked then
    return {'conflict', blocked}
  end

  local path = args[#args]
  local found, size = nil, nil

  if redis.call('EXISTS', keys[1]) == 1 then
    found, size = shape(keys[1], path)
    if found and found ~= 'array' and not (found == 'object' and size == 0) then
      return {'conflict', #args - first - 1}
    end
  end

  ensure_document(keys[1], args[4], args[3])
  ensure_parents(keys[1], args, first + 2, #args - 1)

  if found ~= 'array' then
    json_set(keys[1], path, '[]')
  end

  local limit = tonumber(args[first + 1])
  local length = redis.call('JSON.ARRAPPEND', keys[1], path, args[first])[1]
  if limit > 0 and length > limit then
    redis.call('JSON.ARRTRIM', keys[1], path, length - limit, length - 1)
    length = limit
  end

  return finish(keys, args, tokens, length)
end

--[[
  Takes a lock in one step with what it depends on.

  KEYS: the document, its ended mark, then the locks of the path's scope: the
  whole session first, the path's own last.
  ARGV: the lock's lifetime in ms, the token to take it with, seen ('1' when
  the caller has seen the document), then one token per lock above the path,
  '' for one the caller does not hold.

  Answers {'ended'} for an ended id, or a document the caller has seen and
  that is gone, and creates nothing; {'locked', i} when another holder has
  the i-th lock of the scope, the path's own included; else takes the lock
  and answers {'taken'}. A new session's id is locked before its first write
  creates the document.
]]
local function lock(keys, args)
  if gone(keys, args[3]) then
    return {'ended'}
  end

  local tokens = {}
  for i = 4, #args do
    tokens[i - 3] = args[i]
  end

  local index = foreign_lock(keys, 3, #keys - 1, tokens)
  if index then
    return {'locked', index}
  end

  if redis.call('SET', keys[#keys], args[2], 'NX', 'PX', args[1]) then
    return {'taken'}
  end

  return {'locked', #keys - 2}
end

--[[
  Reads in one step with the lock check.

  KEYS: the document, its ended mark, the locks to respect.
  ARGV: the mode ('get' reads, 'type' tells whether a value is there), seen
  ('1' when the caller has seen the document), one token per lock, then the
  JSONPaths.

  Answers {'ended'} for an ended id, or a document the caller has seen and
  that is gone, without waiting for any lock; {'absent'} for any other id
  without a document; {'locked', i} when another holder has the i-th lock;
  else {'ok', ...} with one result per path.
]]
local function read(keys, args)
  if gone(keys, args[2]) then
    return {'ended'}
  end

  local locks = #keys - 2
  local tokens = {}
  for i = 1, locks do
    tokens[i] = args[2 + i]
  end

  local index = foreign_lock(keys, 3, #keys, tokens)
  if index then
    return {'locked', index}
  end

  if redis.call('EXISTS', keys[1]) == 0 then
    return {'absent'}
  end

  local reply = {'ok'}
  for i = 3 + locks, #args do
    if args[1] == 'type' then
      reply[#reply + 1] = #redis.call('JSON.TYPE', keys[1], args[i])
    else
      reply[#reply + 1] = redis.call('JSON.GET', keys[1], args[i])
    end
  end

  return reply
end

-- How many of the values a JSONPath matches in the document hold something:
-- a scalar, a null, or an object or a list that is not empty.
local function filled(key, path)
  local objects = redis.call('JSON.OBJLEN', key, path)
  local lists = redis.call('JSON.ARRLEN', key, path)
  local count = 0

  -- each answers a length per match, nil where the match is of another type
  for i = 1, #objects do
    local size = objects[i] or lists[i]
    if not size or size > 0 then
      count = count + 1
    end
  end

  return count
end

-- A time as decimal text, '' for anything that is no whole number from 0 up:
-- some clients misread an integer reply above 2^31 - 1.
local function time_text(value)
  if type(value) == 'number' and value >= 0 and value == math.floor(value) then
    return string.format('%.0f', value)
  end

  return ''
end

--[[
  KEYS: the document, its ended mark, the copy an id change keeps aside.
  ARGV: the lifetime in ms, the metadata's JSONPath, seen ('1' when the
  caller has seen the document).

  Answers {'moving', new id, the mark's lifetime left in ms} for an id whose
  change has its document aside: the change is at work, or it failed and
  left the copy behind. Answers {'ended'} for any other ended id, or a
  document the caller has seen and that is gone; {'absent'} when there is
  no document otherwise; or {state, created, last used} with the last used
  time from before this touch, each time as text ('' where the metadata
  lacks it). The state is 'live' when a top-level key other than the
  metadata holds something, and 'empty' when each holds an empty object or
  an empty list; what lies deeper is not looked into. Creates nothing.
]]
local function touch(keys, args)
  local mark = redis.call('GET', keys[2])
  if mark and redis.call('EXISTS', keys[3]) == 1 then
    return {'moving', mark, redis.call('PTTL', keys[2])}
  end

  if gone(keys, args[3]) then
    return {'ended'}
  end

  if redis.call('EXISTS', keys[1]) == 0 then
    return {'absent'}
  end

  local time = now()
  local found = cjson.decode(redis.call('JSON.GET', keys[1], args[2]))[1]
  local created, used = nil, nil

  if type(found) == 'table' then
    created = found['c']
    used = found['u']
    json_set(keys[1], args[2] .. '["u"]', time)
  else
    json_set(keys[1], args[2], '{"c":' .. time .. ',"u":' .. time .. '}')
  end

  redis.call('PEXPIRE', keys[1], args[1])

  -- the top-level values that hold something, the metadata's left out; '$.*'
  -- matches every one of them whatever its key, so no key is put in a path
  local state = 'empty'
  if filled(keys[1], '$.*') > filled(keys[1], args[2]) then
    state = 'live'
  end

  return {state, time_text(created), time_text(used)}
end

--[[
  Ends one id: sets its mark and deletes its document in one step.

  KEYS: the document, its ended mark, the copy an id change keeps aside.
  ARGV: the mark's lifetime in ms, the value of a mark that names no
  successor.

  A mark that is already there keeps its value, which may name the id the
  session moved to, and gets a new lifetime. Answers the value the mark holds
  afterwards, always a string.
]]
local function end_id(keys, args)
  local previous = redis.call('GET', keys[2])
  if previous then
    redis.call('PEXPIRE', keys[2], args[1])
  else
    redis.call('SET', keys[2], args[2], 'PX', args[1])
  end

  redis.call('DEL', keys[1], keys[3])

  return previous or args[2]
end

--[[
  The first step of an id change, on the old id.

  KEYS: the document, its ended mark, the copy kept aside.
  ARGV: the mark's lifetime in ms, the new id, seen ('1' when the caller has
  seen the document), the lifetime of the copy kept aside in ms.

  Refused with {'ended'} when the mark exists, or the caller has seen the
  document and it is gone. Otherwise reads the document, marks the id with
  the new id and moves the document aside, all in one step, so no write
  reaches the old id after its data was read. Answers {'left'}, with the
  document as JSON.GET gives it for "$" when there was one.

  The copy aside lives until the new id has the document, or its own
  lifetime ends: a move whose answer was lost is asked again with the same
  new id, which the mark names then, and answered from the copy, and a move
  whose second step failed puts the copy back (restore).
]]
local function leave(keys, args)
  if redis.call('GET', keys[2]) == args[2] then
    local kept = redis.call('JSON.GET', keys[3], '$')
    if not kept then
      return {'left'}
    end

    return {'left', kept}
  end

  if gone(keys, args[3]) then
    return {'ended'}
  end

  -- moved before the mark is set: a user refused RENAME leaves the session
  -- where it was
  local document = redis.call('JSON.GET', keys[1], '$')
  if document then
    redis.call('RENAME', keys[1], keys[3])
    redis.call('PEXPIRE', keys[3], args[4])
  end

  redis.call('SET', keys[2], args[2], 'PX', args[1])

  if not document then
    return {'left'}
  end

  return {'left', document}
end

-- The last step of an id change, on the old id: the new id has the
-- document, or will not take it. KEYS: the copy kept aside. Answers the
-- number of keys deleted.
local function moved(keys, args)
  return redis.call('DEL', keys[1])
end

--[[
  Closes the new id of an id change that is to be undone, so that no try of
  its second step stores the document there afterwards.

  KEYS: the new id's document, its ended mark.
  ARGV: the mark's lifetime in ms, the mark's value for an id that never got
  the document.

  Answers 'arrived' when the id has a document: the second step stored it
  after all. Otherwise sets the mark, unless there is one, and answers
  'shut', also when an earlier try set it; 'ended' for a mark of any other
  value, which an end() or an id change of that id set.
]]
local function shut(keys, args)
  if redis.call('EXISTS', keys[1]) == 1 then
    return 'arrived'
  end

  local mark = redis.call('GET', keys[2])
  if not mark then
    redis.call('SET', keys[2], args[2], 'PX', args[1])

    return 'shut'
  end

  if mark == args[2] then
    return 'shut'
  end

  return 'ended'
end

--[[
  Undoes an id change whose new id did not get the document: the copy kept
  aside becomes the old id's document again and the mark goes. It moves and
  deletes, and adds nothing, so it runs on a full server.

  KEYS: the old id's document, its ended mark, the copy kept aside.
  ARGV: the new id, the lifetime in ms.

  Only while the mark names the new id and the copy is there: an end() of
  the old id deletes the copy. Answers 'restored'; 'back' when there is no
  mark and the document is there, as after an earlier try; else 'gone'.
]]
local function restore(keys, args)
  if redis.call('GET', keys[2]) == args[1] and redis.call('EXISTS', keys[3]) == 1 then
    redis.call('RENAME', keys[3], keys[1])
    redis.call('PEXPIRE', keys[1], args[2])
    redis.call('DEL', keys[2])

    return 'restored'
  end

  if redis.call('EXISTS', keys[2]) == 0 and redis.call('EXISTS', keys[1]) == 1 then
    return 'back'
  end

  return 'gone'
end

--[[
  The read of a copy: the document of a live id.

  KEYS: the document, its ended mark.
  ARGV: seen ('1' when the caller has seen the document).

  Answers {'ended'} for an ended id, or a document the caller has seen and
  that is gone; else {'read'} with the document as JSON.GET gives it for "$"
  when there is one.
]]
local function snapshot(keys, args)
  if gone(keys, args[1]) then
    return {'ended'}
  end

  local document = redis.call('JSON.GET', keys[1], '$')
  if not document then
    return {'read'}
  end

  return {'read', document}
end

--[[
  The second step of an id change, on the new id.

  KEYS: the document, its ended mark.
  ARGV: the lifetime in ms, the document as leave or snapshot answered it,
  again ('1' when an earlier try of the same step may have stored it).

  Answers 1 when stored, 0 when the id has a document already, which is never
  overwritten, -1 when the id is ended. Asked again, a document there is the
  one the earlier try stored: the new id is the caller's own, unknown to any
  other, and is answered 1.
]]
local function arrive(keys, args)
  if redis.call('EXISTS', keys[2]) == 1 then
    return -1
  end

  if redis.call('EXISTS', keys[1]) == 1 then
    if args[3] == '1' then
      return 1
    end

    return 0
  end

  -- "$" answers its one match inside a JSON array
  json_set(keys[1], '$', string.sub(args[2], 2, -2))
  redis.call('PEXPIRE', keys[1], args[1])

  return 1
end

-- KEYS: the lock. ARGV: the token it was taken with. Answers 1 when it was
-- given back, 0 when it no longer held the token.
local function release(keys, args)
  return release_own(keys[1], args[1])
end

-- allow-oom: what starts, ends or removes from a session and what gives a
-- lock back must work when the server is full and refuses writes that add
-- data. An id change is refused then as a whole: leave moves the old
-- document aside, and arrive, which may add a copy, could not store it.
-- One that the server refuses between its steps is undone: shut adds no
-- more than a mark, and restore moves the copy back.
local function register(name, callback, flags)
  redis.register_function{function_name = LIBRARY .. '_' .. name, callback = callback, flags = flags}
end

register('set', set, {})
register('remove', remove, {'allow-oom'})
register('take', take, {'allow-oom'})
register('increment', increment, {})
register('append', append, {})
register('lock', lock, {})
register('touch', touch, {'allow-oom'})
register('end', end_id, {'allow-oom'})
register('leave', leave, {})
register('arrive', arrive, {})
register('moved', moved, {'allow-oom'})
register('shut', shut, {'allow-oom'})
register('restore', restore, {'allow-oom'})
register('release', release, {'allow-oom'})
register('read', read, {'no-writes'})
register('snapshot', snapshot, {'no-writes'})
