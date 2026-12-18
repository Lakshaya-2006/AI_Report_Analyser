# AI-Based Report Analyser – Chatbot (MVP)

A plain-PHP + vanilla-JS + Chart.js + Ollama chatbot that lets non-technical users upload Excel (`.xlsx`, `.xls`) or CSV files and query them in plain English. All numbers, tables, insights, and charts are computed in PHP from the uploaded dataset — the LLM only translates natural language into a structured JSON query plan.

## Requirements
- PHP 8.1+ (with `curl`, `mbstring`, `zip`, `xml`, `gd`)
- Composer
- Local [Ollama](https://ollama.com) running at `http://localhost:11434` with `qwen2.5:7b` pulled

## Setup & Run Commands
```bash
composer install
ollama pull qwen2.5:7b
php generate_samples.php       # creates samples/invoices.csv, Company_Invoices.xlsx, leads.csv, students.csv, students.xlsx
php tests/run_tests.php        # unit & integration tests (no Ollama required)
php tests/ollama_check.php     # live query-plan test against Ollama
php -S localhost:8000          # open http://localhost:8000 in your browser
```

## Architecture (No Hallucinated Numbers)
1. **Ingest (`src/Ingest.php`)**: Auto-detects CSV delimiters (`,`, `;`, `\t`, `|`), strips UTF-8 BOM, normalizes headers, converts Excel date serials and multiple date formats (`YYYY-MM-DD`, `DD/MM/YYYY`, etc.) to `YYYY-MM-DD`, strips currency symbols/commas/percent signs, drops blank rows, removes duplicate rows, and counts missing cells & type inconsistencies.
2. **Query Plan (`src/Analyst.php` + `src/OllamaClient.php`)**: Sends only the dataset schema (column names, types, min/max or sample values), today's date, and the last 4 chat turns to Ollama (`format: "json"`, `temperature: 0`, `stream: false`). Supports single plans (`aggregate`, `list`, `summary`) and multi-section `report` plans.
3. **Execution (`src/QueryEngine.php`)**: Validates and fuzzy-matches column names, retries the LLM once on invalid JSON or unknown columns, executes filters, grouping, date bucketing (`day`, `month`, `quarter`, `year`), aggregations (`sum`, `avg`, `count`, `min`, `max`, `count_distinct`), sorting, and limits on the real rows.
4. **Insights & Charts (`src/Insights.php`, `src/ChartBuilder.php`)**: Computes highest/lowest share of total, period-over-period trends, z-score anomalies (`|z| >= 2.0`), actionable recommendations, and Chart.js configs (`bar`, `line`, `pie`, `doughnut`, `area`, and multi-series comparative charts).

## MVP Design Choices & Assumptions
- **Excel sheet selection**: Reads the active worksheet (`getActiveSheet()`) of uploaded `.xlsx`/`.xls` files.
- **Session storage**: One cleaned dataset per PHP session stored as JSON in `storage/<session_id>.json`; temporary files in `uploads/` are deleted immediately after parsing.
- **File size & table display limits**: Configurable in `config.php` (`MAX_UPLOAD_MB = 10`, `MAX_TABLE_ROWS = 200`, `USE_LLM_EXPLANATION = false`).
- **Response wording**: By default (`USE_LLM_EXPLANATION = false`), answer sentences are deterministically generated from computed numbers in PHP for speed and zero hallucination; setting `USE_LLM_EXPLANATION = true` enables a second LLM wording call grounded strictly on the computed result.
