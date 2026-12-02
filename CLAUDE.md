# GuestPulse Monorepo

GuestPulse is a hotel operations issue tracking system, split into two
independently-deployed apps in this repo:

- **`backend/`** — Laravel API (PHP), deployed via FTP to shared hosting
  (`ftp.anvayabali.com:/pulse`, credentials in `backend/.vscode/sftp.json`,
  gitignored). Live at `https://pulse-api.anvayabali.com`. See
  `backend/CLAUDE.md`.
- **`frontend/`** — React/Vite app, deployed to Vercel. Live at
  `https://pulse.anvayabali.com`. Also hosts the MCP endpoint
  (`frontend/api/mcp.js`) exposing the backend's AI tools. See
  `frontend/CLAUDE.md`.

This repo was consolidated from two separate GitHub repos
(`thelastpsycho/pulse` and `thelastpsycho/pulsev2`) into one, with full
commit history preserved under each subdirectory. The Vercel project
("pulsev2") still auto-deploys from the old `thelastpsycho/pulsev2` repo
until its Git connection is manually repointed to this repo with root
directory `frontend` in the Vercel dashboard (Project Settings → Git).

Each app has its own dependencies, env files, and build process — work
inside `backend/` or `frontend/` as if it were the repo root for that app.
