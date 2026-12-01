// In-memory IndexedDB for games served from game.chuyenbienhoa.com (an opaque
// origin has no IndexedDB). Its contents ride along with the player's save:
// restored from window.__cyoIdbRestore before the game runs, dumped after each
// write transaction and handed to the save through window.__cyoSync.
import * as F from 'fake-indexeddb';

const names = ['IDBCursor', 'IDBCursorWithValue', 'IDBDatabase', 'IDBFactory', 'IDBIndex', 'IDBKeyRange',
  'IDBObjectStore', 'IDBOpenDBRequest', 'IDBRequest', 'IDBTransaction', 'IDBVersionChangeEvent'];
const idb = F.indexedDB;
try { Object.defineProperty(window, 'indexedDB', { configurable: true, enumerable: true, get: () => idb }); } catch (e) {}
for (const n of names) {
  try { Object.defineProperty(window, n, { configurable: true, writable: true, value: F[n] }); } catch (e) {}
}

// ---- values <-> JSON ----------------------------------------------------------
function b64(bytes) {
  let s = '';
  for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
  return btoa(s);
}
function unb64(str) {
  const s = atob(str);
  const out = new Uint8Array(s.length);
  for (let i = 0; i < s.length; i++) out[i] = s.charCodeAt(i);
  return out;
}
const TYPED = { Int8Array, Uint8Array, Uint8ClampedArray, Int16Array, Uint16Array, Int32Array, Uint32Array, Float32Array, Float64Array,
  BigInt64Array: typeof BigInt64Array !== 'undefined' ? BigInt64Array : undefined, BigUint64Array: typeof BigUint64Array !== 'undefined' ? BigUint64Array : undefined };

function enc(v) {
  if (v === undefined) return { $u: 1 };
  if (v === null || typeof v === 'string' || typeof v === 'boolean') return v;
  if (typeof v === 'number') return isFinite(v) ? v : { $n: String(v) };
  if (typeof v === 'bigint') return { $bi: String(v) };
  if (typeof v !== 'object') return { $u: 1 };
  if (Array.isArray(v)) return v.map(enc);
  if (v instanceof Date) return { $d: v.getTime() };
  if (v instanceof ArrayBuffer) return { $ab: b64(new Uint8Array(v)) };
  if (v instanceof DataView) return { $dv: b64(new Uint8Array(v.buffer, v.byteOffset, v.byteLength)) };
  if (ArrayBuffer.isView(v)) return { $ta: v.constructor.name, b: b64(new Uint8Array(v.buffer, v.byteOffset, v.byteLength)) };
  if (v instanceof Map) return { $map: Array.from(v, ([k, x]) => [enc(k), enc(x)]) };
  if (v instanceof Set) return { $set: Array.from(v, enc) };
  if (typeof Blob !== 'undefined' && v instanceof Blob) return { $u: 1 };
  const o = {};
  for (const k of Object.keys(v)) o[k] = enc(v[k]);
  return { $o: o };
}
function dec(v) {
  if (v === null || typeof v !== 'object') return v;
  if (Array.isArray(v)) return v.map(dec);
  if ('$o' in v) { const o = {}; for (const k of Object.keys(v.$o)) o[k] = dec(v.$o[k]); return o; }
  if ('$u' in v) return undefined;
  if ('$n' in v) return Number(v.$n);
  if ('$bi' in v) return BigInt(v.$bi);
  if ('$d' in v) return new Date(v.$d);
  if ('$ab' in v) return unb64(v.$ab).buffer;
  if ('$dv' in v) return new DataView(unb64(v.$dv).buffer);
  if ('$ta' in v) { const T = TYPED[v.$ta] || Uint8Array; const bytes = unb64(v.b); return new T(bytes.buffer, 0, bytes.byteLength / (T.BYTES_PER_ELEMENT || 1)); }
  if ('$map' in v) return new Map(v.$map.map(([k, x]) => [dec(k), dec(x)]));
  if ('$set' in v) return new Set(v.$set.map(dec));
  return v;
}

// Unity's download cache can be many MB and is not progress: not saved.
const SKIP = /^(UnityCache|unity_cache)/i;
const MAX_DUMP_CHARS = 3000000;

function req2p(r) { return new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); }); }

async function dump() {
  const list = await idb.databases();
  const out = [];
  for (const info of list) {
    if (!info.name || SKIP.test(info.name)) continue;
    const db = await req2p(idb.open(info.name));
    try {
      const storeNames = Array.from(db.objectStoreNames);
      const stores = [];
      if (storeNames.length) {
        const tx = db.transaction(storeNames, 'readonly');
        for (const sn of storeNames) {
          const os = tx.objectStore(sn);
          const indexes = Array.from(os.indexNames).map((iname) => {
            const ix = os.index(iname);
            return { name: iname, keyPath: ix.keyPath, unique: ix.unique, multiEntry: ix.multiEntry };
          });
          const records = [];
          await new Promise((res, rej) => {
            const c = os.openCursor();
            c.onsuccess = () => { const cur = c.result; if (!cur) return res(); records.push([enc(cur.primaryKey), enc(cur.value)]); cur.continue(); };
            c.onerror = () => rej(c.error);
          });
          stores.push({ name: sn, keyPath: os.keyPath, autoIncrement: os.autoIncrement, indexes, records });
        }
      }
      out.push({ name: info.name, version: db.version, stores });
    } finally {
      db.close();
    }
  }
  return out;
}

async function restore(list) {
  for (const d of list) {
    await new Promise((res) => {
      const r = idb.open(d.name, d.version || 1);
      r.onupgradeneeded = () => {
        const db = r.result;
        for (const s of d.stores || []) {
          const opts = { autoIncrement: !!s.autoIncrement };
          if (s.keyPath !== null && s.keyPath !== undefined) opts.keyPath = s.keyPath;
          const os = db.createObjectStore(s.name, opts);
          for (const ix of s.indexes || []) os.createIndex(ix.name, ix.keyPath, { unique: !!ix.unique, multiEntry: !!ix.multiEntry });
          for (const [k, v] of s.records || []) {
            try { if (opts.keyPath !== undefined) os.put(dec(v)); else os.put(dec(v), dec(k)); } catch (e) {}
          }
        }
      };
      r.onsuccess = () => { r.result.close(); res(); };
      r.onerror = () => res();
      r.onblocked = () => res();
    });
  }
}

// Restore first: its open requests are queued ahead of the game's.
const pending = window.__cyoIdbRestore;
if (pending) {
  try { restore(JSON.parse(pending)).catch(() => {}); } catch (e) {}
}

// ---- after each write, dump and hand to the save ----------------------------
let timer = null;
let last = null;
function schedule() {
  clearTimeout(timer);
  timer = setTimeout(async () => {
    try {
      const data = await dump();
      const json = data.length ? JSON.stringify(data) : '';
      if (json === last) return;
      if (json.length > MAX_DUMP_CHARS) return;
      last = json;
      if (window.__cyoSync) window.__cyoSync.set('__cyo_idb', json || null);
    } catch (e) {}
  }, 1000);
}
const txn = F.IDBDatabase.prototype.transaction;
F.IDBDatabase.prototype.transaction = function (storeNames, mode, opts) {
  const tx = txn.call(this, storeNames, mode, opts);
  if (mode === 'readwrite') tx.addEventListener('complete', schedule);
  return tx;
};
const del = F.IDBFactory.prototype.deleteDatabase;
F.IDBFactory.prototype.deleteDatabase = function (name) {
  const r = del.call(this, name);
  r.addEventListener('success', schedule);
  return r;
};
const open = F.IDBFactory.prototype.open;
F.IDBFactory.prototype.open = function (name, version) {
  const r = arguments.length > 1 ? open.call(this, name, version) : open.call(this, name);
  r.addEventListener('upgradeneeded', () => { const t = r.transaction; if (t) t.addEventListener('complete', schedule); });
  return r;
};
