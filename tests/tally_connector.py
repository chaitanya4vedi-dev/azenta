"""Exercise the real workstation preview against a disposable Tally XML listener."""
import base64
import json
import subprocess
import threading
import xml.etree.ElementTree as ET
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from tempfile import TemporaryDirectory


company = "Tekvista Test & Co."
requests = []
exports = {
    "AzentaConnectedCompanies": '<COMPANY NAME="Tekvista Test &amp; Co."><ADDRESS.LIST><ADDRESS>Fixture address</ADDRESS></ADDRESS.LIST><GSTIN>19AAAAA0000A1Z5</GSTIN><CIN>U12345WB2020PTC123456</CIN><INCOMETAXNUMBER>AAAAA0000A</INCOMETAXNUMBER></COMPANY><COMPANY NAME="Agile Test"/>',
    "AzentaGroupImport": '<GROUP NAME="Dealer Accounts"><PARENT>Regional Debtors</PARENT></GROUP>'
    '<GROUP NAME="Regional Debtors"><PARENT>Sundry Debtors</PARENT></GROUP>',
    "AzentaLedgerImport": '<LEDGER NAME="Test Dealer"><GUID>party-1</GUID><PARENT>Dealer Accounts</PARENT>'
    '<PINCODE>700001</PINCODE><LEDSTATENAME>West Bengal</LEDSTATENAME><CREDITPERIOD>30 Days</CREDITPERIOD><PAN>BBBBB0000B</PAN><ADDRESS.LIST><ADDRESS>Customer fixture</ADDRESS></ADDRESS.LIST></LEDGER>',
    "AzentaStockItemImport": '<STOCKITEM NAME="Test Stock"><GUID>stock-1</GUID><PARTNO>TEST-1</PARTNO>'
    '<ALIAS>Stock alias</ALIAS><OPENINGVALUE>1000</OPENINGVALUE><COSTINGMETHOD>Average Cost</COSTINGMETHOD><GSTHSNCODE>Not Found</GSTHSNCODE><GSTDETAILS.LIST><APPLICABLEFROM>20200101</APPLICABLEFROM><RATEDETAILS.LIST><GSTRATEDUTYHEAD>IGST</GSTRATEDUTYHEAD><GSTRATE>18</GSTRATE></RATEDETAILS.LIST></GSTDETAILS.LIST>'
    '<HSNDETAILS.LIST><APPLICABLEFROM>20200101</APPLICABLEFROM><HSNCODE>8471</HSNCODE></HSNDETAILS.LIST>'
    '<HSNDETAILS.LIST><APPLICABLEFROM>20990101</APPLICABLEFROM><HSNCODE>1234</HSNCODE></HSNDETAILS.LIST></STOCKITEM>',
    "AzentaVoucherTypeImport": '<VOUCHERTYPE NAME="GST Sales"><PARENT>Sales</PARENT></VOUCHERTYPE>',
    "DayBook": '<VOUCHER VCHTYPE="GST Sales"><GUID>voucher-1</GUID><DATE>20261208</DATE>'
    '<VOUCHERNUMBER>TEST-1</VOUCHERNUMBER><PARTYLEDGERNAME>Test Dealer</PARTYLEDGERNAME><BASICBUYERADDRESS.LIST><BASICBUYERADDRESS>Fixture buyer address</BASICBUYERADDRESS></BASICBUYERADDRESS.LIST><IRN>fixture-irn</IRN>'
    '<ALLLEDGERENTRIES.LIST><LEDGERNAME>Test Dealer</LEDGERNAME><AMOUNT>-300</AMOUNT></ALLLEDGERENTRIES.LIST></VOUCHER>',
    "Bills Receivable": "",
    "Bills Payable": "",
}


class Tally(BaseHTTPRequestHandler):
    def do_POST(self):
        xml = ET.fromstring(self.rfile.read(int(self.headers["Content-Length"])))
        assert xml.findtext("./HEADER/TALLYREQUEST") in ("Export", "Export Data")
        report = xml.findtext("./HEADER/ID") or xml.findtext(".//REPORTNAME")
        if report != "AzentaConnectedCompanies":
            assert xml.findtext(".//SVCURRENTCOMPANY") == company
        if report == "DayBook":
            assert xml.findtext(".//SVFROMDATE") and xml.findtext(".//SVTODATE")
        methods = [method.text for method in xml.findall(".//NATIVEMETHOD")]
        if report == "AzentaLedgerImport":
            assert "PinCode" in methods and "LedStateName" in methods and "IncomeTaxNumber" in methods
        if report == "AzentaStockItemImport":
            assert "Alias" in methods and "OpeningValue" in methods and "HSNDetails" in methods and "CostingMethod" in methods
        requests.append(report)
        self.send_response(200)
        self.send_header("Content-Type", "text/xml")
        self.end_headers()
        self.wfile.write(f"<ENVELOPE>{exports[report]}</ENVELOPE>".encode())


def preview(path, settings):
    payload = base64.b64encode(json.dumps(settings).encode()).decode()
    path.write_text(f"<?php return json_decode(base64_decode('{payload}'), true);")
    return subprocess.run(["php", "bin/tally-workstation.php", "--preview", str(path)], capture_output=True, text=True)


with ThreadingHTTPServer(("127.0.0.1", 0), Tally) as server, TemporaryDirectory() as directory:
    threading.Thread(target=server.serve_forever, daemon=True).start()
    path = Path(directory) / "tally-config.php"
    config = {"company": company, "url": f"http://127.0.0.1:{server.server_port}", "encoding": "utf-8"}
    good = preview(path, config)
    assert good.returncode == 0 and "5 records matched." in good.stdout, (good.stdout, good.stderr)
    assert all(kind + ": 1" in good.stdout for kind in ("company", "customer", "product", "bill", "sync_status")), good.stdout
    assert all(field + ": 1/1 populated" in good.stdout
               for field in ("address", "tax_id", "registration", "postal_code", "state", "alias", "opening_value", "hsn", "billing_address", "credit_period", "gst_rate_history", "buyer_address", "e_invoice_irn", "costing_method")), good.stdout
    assert good.stdout.count("pan: 1/1 populated") == 2
    assert all(secret not in good.stdout for secret in ("700001", "Stock alias", "AAAAA0000A", "BBBBB0000B", "fixture-irn"))
    assert requests == list(exports), requests
    requests.clear()
    wrong = preview(path, config | {"company": "Missing company"})
    assert wrong.returncode == 1 and requests == ["AzentaConnectedCompanies"], (wrong.stderr, requests)
    requests.clear()
    history = {"history_only": True, "voucher_from": "2026-12-01", "voucher_to": "2026-12-10"}
    backfill = preview(path, config | history)
    assert backfill.returncode == 0 and "2 records matched." in backfill.stdout, (backfill.stdout, backfill.stderr)
    assert requests == ["AzentaConnectedCompanies", "AzentaVoucherTypeImport", "DayBook"], requests
    requests.clear()
    out_of_window = preview(path, config | history | {"voucher_to": "2026-12-07"})
    assert out_of_window.returncode == 1, (out_of_window.stdout, out_of_window.stderr)
    server.shutdown()

print("Passed: read-only Tally export, exact company selection, nested ledger groups, custom invoice types and rolling dates.")
