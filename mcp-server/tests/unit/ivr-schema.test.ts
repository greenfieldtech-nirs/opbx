import { describe, expect, it } from "vitest";
import { allTools } from "../../src/tools/registry.js";
import "../../src/tools/index.js";

const update = allTools().find((tool) => tool.name === "update_ivr_menu")!;

const menu = (option: Record<string, unknown>, failover = "hangup") => ({
  id: 1,
  name: "Main",
  tts_text: "Hello",
  max_timeout: 5,
  inter_digit_timeout: 3,
  max_turns: 2,
  failover_destination_type: failover,
  failover_destination_id: failover === "hangup" ? null : 4,
  status: "active",
  options: [{ input_digits: "1", priority: 1, ...option }],
});

const accepts = (input: unknown) => update.inputSchema.safeParse(input).success;

describe("update_ivr_menu input", () => {
  it("accepts a hang up key with no destination id, omitted or null", () => {
    expect(accepts(menu({ destination_type: "hangup" }))).toBe(true);
    expect(accepts(menu({ destination_type: "hangup", destination_id: null }))).toBe(true);
  });

  it("accepts a call queue on a key and a call queue or business hours failover", () => {
    const key = { destination_type: "call_queue", destination_id: 3 };
    expect(accepts(menu(key, "call_queue"))).toBe(true);
    expect(accepts(menu(key, "business_hours"))).toBe(true);
  });

  it("refuses an unknown destination type", () => {
    expect(accepts(menu({ destination_type: "voicemail", destination_id: 3 }))).toBe(false);
  });
});
