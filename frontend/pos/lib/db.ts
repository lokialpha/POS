import Dexie, { type Table } from "dexie";

export interface OutboxRecord {
  id: string;
}

class PosDatabase extends Dexie {
  outbox!: Table<OutboxRecord, string>;

  constructor() {
    super("pos");
    this.version(1).stores({
      outbox: "id",
    });
  }
}

let database: PosDatabase | undefined;

export function getPosDatabase(): PosDatabase {
  if (typeof indexedDB === "undefined") {
    throw new Error("IndexedDB is unavailable outside the browser.");
  }

  database ??= new PosDatabase();
  return database;
}
