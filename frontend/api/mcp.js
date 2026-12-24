import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StreamableHTTPServerTransport } from "@modelcontextprotocol/sdk/server/streamableHttp.js";
import { z } from "zod";

const API_BASE_URL = process.env.PULSE_MCP_API_BASE_URL;
const SERVICE_EMAIL = process.env.PULSE_MCP_EMAIL;
const SERVICE_PASSWORD = process.env.PULSE_MCP_PASSWORD;
const ACCESS_KEY = process.env.MCP_ACCESS_KEY;

let cachedToken = null;

async function login() {
  const res = await fetch(`${API_BASE_URL}/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      email: SERVICE_EMAIL,
      password: SERVICE_PASSWORD,
      device_name: "mcp-server",
    }),
  });
  if (!res.ok) {
    throw new Error(`Pulse login failed (${res.status}): ${await res.text()}`);
  }
  const data = await res.json();
  cachedToken = data.token;
  return cachedToken;
}

async function pulseTool(name, body) {
  if (!cachedToken) await login();

  const call = (token) =>
    fetch(`${API_BASE_URL}/ai/tools/${name}`, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Authorization: `Bearer ${token}`,
      },
      body: JSON.stringify(body),
    });

  let res = await call(cachedToken);
  if (res.status === 401) {
    res = await call(await login());
  }
  if (!res.ok) {
    throw new Error(`Pulse API error (${res.status}): ${await res.text()}`);
  }
  return res.json();
}

function buildServer() {
  const server = new McpServer({ name: "guestpulse", version: "1.0.0" });

  server.tool(
    "summary",
    "Summary of GuestPulse issues for a period: counts, trends, top items.",
    {
      period: z.string().optional().describe("e.g. last_week, last_month, today"),
      start_date: z.string().optional(),
      end_date: z.string().optional(),
      limit: z.number().optional(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("summary", args)) }],
    }),
  );

  server.tool(
    "room-search",
    "Find issues related to a specific hotel room number.",
    {
      room_number: z.string(),
      limit: z.number().optional(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("room-search", args)) }],
    }),
  );

  server.tool(
    "guest-search",
    "Find issues related to a guest by name.",
    {
      guest_name: z.string(),
      limit: z.number().optional(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("guest-search", args)) }],
    }),
  );

  server.tool(
    "search-issues",
    "Keyword search across issue title/description/location, optionally scoped to a date " +
      "range or status. Use this for open-ended topic questions (e.g. 'complaints about " +
      "non-balcony rooms' -> query: 'balcony', exclude the ones you don't want, or just read " +
      "through matches). Results are paginated via limit/offset — check has_more and total_found " +
      "to decide whether to fetch more pages before summarizing.",
    {
      query: z.string().describe("Keyword to search for in title, description, or location"),
      exclude: z.string().optional().describe("Keyword to exclude from the same fields"),
      period: z.string().optional().describe("e.g. last_week, last_month, this_month, today"),
      start_date: z.string().optional(),
      end_date: z.string().optional(),
      status: z.string().optional().describe("e.g. open, closed"),
      limit: z.number().optional().describe("Max results per page (default 50, max 200)"),
      offset: z.number().optional().describe("Number of matches to skip, for pagination"),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("search-issues", args)) }],
    }),
  );

  server.tool(
    "department-stats",
    "Open/closed issue counts per department.",
    {
      period: z.string().optional(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("department-stats", args)) }],
    }),
  );

  server.tool(
    "urgent-issues",
    "List the most urgent open issues.",
    {
      limit: z.number().optional(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("urgent-issues", args)) }],
    }),
  );

  server.tool(
    "issue-detail",
    "Full details of a single complaint/issue by id, including comments.",
    {
      id: z.number(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("issue-detail", args)) }],
    }),
  );

  server.tool(
    "create-issue",
    "Create a new GuestPulse issue (complaint). Every field is required — do not " +
      "call this until you have gathered all of them from the user; ask follow-up " +
      "questions for anything missing rather than guessing or leaving it blank.",
    {
      title: z.string().describe("Short issue title"),
      description: z.string().describe("Full description of what happened"),
      location: z.string().describe("Where the issue occurred, e.g. 'Room', 'Lobby'"),
      guest_name: z.string().describe("Guest's name"),
      room_number: z.string().describe("Room number"),
      priority: z.enum(["low", "medium", "high", "urgent"]),
      source: z.string().describe("How it was reported, e.g. 'phone', 'in-person', 'email'"),
      nationality: z.string().describe("Guest's nationality"),
      contact: z.string().describe("Guest's contact info (phone or email)"),
      checkin_date: z.string().describe("YYYY-MM-DD"),
      checkout_date: z.string().describe("YYYY-MM-DD, on or after checkin_date"),
      issue_date: z.string().describe("YYYY-MM-DD, date the issue occurred"),
      issue_type: z.string().describe("Issue type name (matched by name against existing types, e.g. 'Air Conditioning')"),
      departments: z.array(z.string()).min(1).describe("Responsible department name(s), e.g. ['Engineering']"),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("create-issue", args)) }],
    }),
  );

  server.tool(
    "update-issue",
    "Update fields on an existing open issue. Only open issues can be edited — " +
      "closed/verified ones will be rejected. Only pass the fields you want to " +
      "change; omitted fields are left as-is. Passing departments or issue_type " +
      "replaces the existing assignment entirely, not merges with it.",
    {
      id: z.number(),
      title: z.string().optional(),
      description: z.string().optional(),
      location: z.string().optional(),
      guest_name: z.string().optional(),
      room_number: z.string().optional(),
      priority: z.enum(["low", "medium", "high", "urgent"]).optional(),
      source: z.string().optional(),
      nationality: z.string().optional(),
      contact: z.string().optional(),
      checkin_date: z.string().optional().describe("YYYY-MM-DD"),
      checkout_date: z.string().optional().describe("YYYY-MM-DD"),
      issue_date: z.string().optional().describe("YYYY-MM-DD"),
      recovery: z.string().optional().describe("Recovery action taken"),
      recovery_cost: z.number().optional(),
      training: z.boolean().optional(),
      issue_type: z.string().optional().describe("Issue type name, matched by name"),
      departments: z.array(z.string()).min(1).optional().describe("Replaces existing department assignment"),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("update-issue", args)) }],
    }),
  );

  server.tool(
    "close-issue",
    "Close an open issue. Optionally record the recovery action, its cost, and " +
      "whether staff training is needed, in the same call.",
    {
      id: z.number(),
      recovery: z.string().optional().describe("What was done to resolve it"),
      recovery_cost: z.number().optional(),
      training: z.boolean().optional(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("close-issue", args)) }],
    }),
  );

  server.tool(
    "add-comment",
    "Add a comment/note to an existing issue.",
    {
      issue_id: z.number(),
      body: z.string(),
    },
    async (args) => ({
      content: [{ type: "text", text: JSON.stringify(await pulseTool("add-comment", args)) }],
    }),
  );

  return server;
}

export default async function handler(req, res) {
  if (!ACCESS_KEY || req.query.key !== ACCESS_KEY) {
    res.statusCode = 404;
    res.setHeader("Content-Type", "text/plain");
    res.end("Not found");
    return;
  }

  const server = buildServer();
  const transport = new StreamableHTTPServerTransport({ sessionIdGenerator: undefined });

  res.on("close", () => {
    transport.close();
    server.close();
  });

  await server.connect(transport);
  await transport.handleRequest(req, res, req.body);
}
