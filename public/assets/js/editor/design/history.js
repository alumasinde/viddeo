// Snapshot-based undo/redo over the serialized document.
export class History {
  constructor(limit = 100) { this.limit = limit; this.stack = []; this.index = -1; }
  reset(snapshot) { this.stack = [snapshot]; this.index = 0; }
  push(snapshot) {
    if (this.stack[this.index] === snapshot) return false;
    this.stack = this.stack.slice(0, this.index + 1);
    this.stack.push(snapshot);
    if (this.stack.length > this.limit) this.stack.shift();
    this.index = this.stack.length - 1;
    return true;
  }
  canUndo() { return this.index > 0; }
  canRedo() { return this.index < this.stack.length - 1; }
  undo() { return this.canUndo() ? this.stack[--this.index] : null; }
  redo() { return this.canRedo() ? this.stack[++this.index] : null; }
}
