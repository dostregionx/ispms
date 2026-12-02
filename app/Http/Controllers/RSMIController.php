<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RSMIController extends Controller
{
    public function index(Request $request)
    {
        $month = $request->query('month', now()->format('m'));
        $year = $request->query('year', now()->format('Y'));

        $rsmi = $this->fetchRsmi($month, $year);

        return inertia('reports/rsmi/page', [
            'rsmi' => $rsmi,
        ]);
    }

    public function show(Request $request)
    {
        $month = $request->query('month', now()->format('m'));
        $year = $request->query('year', now()->format('Y'));

        $rsmi = $this->fetchRsmi($month, $year);

        return response()->json($rsmi);
    }




    private function fetchRsmi($month, $year): array
    {
        DB::statement('SET SESSION group_concat_max_len = 1048576');

        return DB::select("
            WITH report_cutoff AS (
                SELECT DATE_ADD(
                    LAST_DAY(
                        STR_TO_DATE(CONCAT(?, '-', ?, '-01'), '%Y-%m-%d')
                    ),
                    INTERVAL 1 DAY
                ) AS cutoff_date
            ),
            inventory_asof AS (
                SELECT
                    ii.invitemsid,
                    ii.stock_no,
                    ii.item,
                    ii.uomid,
                    uom.name AS uom_name,
                    ii.unit_cost,
                    st.created_at
                FROM tblinventory_items AS ii
                JOIN tbluom AS uom
                    ON uom.uomid = ii.uomid
                JOIN tblstockin AS st
                    ON st.POnumber = ii.POnumber
                CROSS JOIN report_cutoff AS cutoff
                WHERE st.created_at < cutoff.cutoff_date
            ),
            ranked_inventory AS (
                SELECT
                    inventory_asof.*,
                    ROW_NUMBER() OVER (
                        PARTITION BY stock_no
                        ORDER BY created_at DESC, invitemsid DESC
                    ) AS row_num
                FROM inventory_asof
            ),
            latest_item AS (
                SELECT stock_no, item, uomid, uom_name
                FROM ranked_inventory
                WHERE row_num = 1
            ),
            avg_cost AS (
                SELECT
                    inventory_asof.stock_no,
                    AVG(inventory_asof.unit_cost) AS avg_unit_cost
                FROM inventory_asof
                JOIN latest_item
                    ON latest_item.stock_no = inventory_asof.stock_no
                   AND latest_item.uomid = inventory_asof.uomid
                GROUP BY inventory_asof.stock_no
            ),
            agg AS (
                SELECT
                    rs.supervisor,
                    ern.risno,
                    rd.stock_no,
                    SUM(rd.quantity) AS total_quantity
                FROM tblrequest_summary AS rs
                JOIN tblrequest_details AS rd
                    ON rd.requestsummaryid = rs.requestsummaryid
                LEFT JOIN tblemprisno AS ern
                    ON ern.empnumber = rs.supervisor
                WHERE rs.xstatus = 'Served'
                  AND rd.is_served = 1
                  AND MONTH(rs.requestDate) = ?
                  AND YEAR(rs.requestDate) = ?
                  AND EXISTS (
                      SELECT 1
                      FROM inventory_asof AS eligible
                      WHERE eligible.stock_no = rd.stock_no
                  )
                GROUP BY rs.supervisor, ern.risno, rd.stock_no
            )
            SELECT
                agg.risno,
                agg.supervisor,
                GROUP_CONCAT(
                    CONCAT(
                        agg.stock_no, ';',
                        latest_item.item, ';',
                        latest_item.uom_name, ';',
                        agg.total_quantity, ';',
                        ROUND(avg_cost.avg_unit_cost, 2), ';',
                        ROUND(avg_cost.avg_unit_cost * agg.total_quantity, 2)
                    )
                    ORDER BY agg.stock_no
                    SEPARATOR '~'
                ) AS details
            FROM agg
            JOIN latest_item
                ON latest_item.stock_no = agg.stock_no
            JOIN avg_cost
                ON avg_cost.stock_no = agg.stock_no
            GROUP BY agg.supervisor, agg.risno
        ", [$year, $month, $month, $year]);
    }
}
