<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use App\Models\OrderItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class AdminController extends Controller
{
    public function pending()
    {
        $users = User::where('role', 'pending')->get();
        return view('admin.pending', compact('users'));
    }

    public function approve(User $user)
    {
        if ($user->role !== 'pending') {
            return redirect()->route('admin.pending')->with('status', 'Пользователь уже одобрен или имеет другую роль.');
        }

        $user->update(['role' => 'customer']); // или 'partner'
        return redirect()->route('admin.pending')->with('status', 'User approved!');
    }
    public function dashboard(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        Log::info('Admin dashboard route reached');

        // Считаем сумму по существующей колонке square_meters за текущий месяц
        $totalSquare = \App\Models\Order::whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('square_meters');

        return view('admin.dashboard', [
            'totalSquare' => round($totalSquare, 2)
        ]);
    }
    public function clients()
    {
        $clients = \App\Models\Customer::all();
        return view('admin.clients.index', compact('clients'));
    }

    public function editClient($id): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $client = \App\Models\Customer::findOrFail($id);
        return view('admin.clients.edit', compact('client'));
    }

    public function updateClient(Request $request, $id): \Illuminate\Http\RedirectResponse
    {
        $client = \App\Models\Customer::findOrFail($id);
        $client->update($request->all());

        return redirect()->route('admin.clients')->with('status', 'Client updated successfully!');
    }
    public function fullStatistics(Request $request)
    {
        $month = $request->input('month', now()->month);
        $year = $request->input('year', now()->year);

        $startOfMonth = \Carbon\Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        // 1. Загружаем данные
        $orders = Order::with(['items.milling', 'items.facadeType', 'paintShop'])
            ->whereBetween('created_at', [$startOfMonth, $startOfMonth->copy()->endOfMonth()->endOfDay()])
            ->get();

        // 2. Общие финансовые показатели (по заказам)
        $totalMoney = $orders->sum('total_price');
        $actuallyPaid = $orders->sum('paid_amount');
        $debt = $totalMoney - $actuallyPaid;

        // 3. Обработка позиций (цеха + фрезеровки + исключения витрин)
        $completedOrders = Order::with(['items.milling', 'items.facadeType', 'paintShop', 'status'])
            ->whereNotNull('date_ready')
            ->whereBetween('date_ready', [$startOfMonth, $startOfMonth->copy()->endOfMonth()->endOfDay()])
            ->get();
        $allItems = collect();
        foreach ($completedOrders as $order) {
            $parentMillingName = $order->milling->name_en ?? 'Без фрезы';
            $workshopName = $order->paintShop->name ?? 'Не распределено';
            $workshopId = $order->paint_shop_id ?? 0;

            foreach ($order->items as $item) {
                $item->row_square = ($item->height * $item->width / 1_000_000) * $item->quantity;
                $item->workshop_id = $workshopId;
                $item->workshop_name = $workshopName;

                $fName = $item->facadeType->name_en ?? '';

                // Схлопываем витрины (s.o, s.c, s.x) в основную фрезу
                $isWindow = false;
                foreach (['s.o', 's.c', 's.x'] as $prefix) {
                    if (str_starts_with(strtolower(trim($fName)), $prefix)) {
                        $isWindow = true;
                        break;
                    }
                }

                $inheritFromParent = ['by drawings', 'bevel', 'contour_vienna', 'contour_bravo', 'contour_viennaGL', 'contour'];

                $isByDrawing = in_array(strtolower(trim($fName)), $inheritFromParent);

                if ($fName && !$isWindow && !$isByDrawing && !in_array($fName, ['—', '', ' ', '-'])) {
                    $item->stat_name = $fName;
                } else {
                    $item->stat_name = $parentMillingName;
                }

                $allItems->push($item);
            }
        }

        // 4. Группировка для таблиц и общая квадратура
        $statsByWorkshop = $allItems->groupBy('workshop_id');
        $totalM2 = $orders->sum(fn($order) => $order->getTotalSquareAttribute());

        // 5. Данные для круговой диаграммы (Доли цехов)
        $chartLabels = [];
        $chartData = [];
        foreach ($statsByWorkshop as $id => $workshopItems) {
            $chartLabels[] = $workshopItems->first()->workshop_name;
            $chartData[] = $workshopItems->sum('row_square');
        }

        // 6. Данные для линейного графика (Динамика по дням)
        $daysInMonth = $startOfMonth->daysInMonth;
        $dailyLabels = [];
        $dailyData = [];

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dateString = $startOfMonth->copy()->day($day)->format('d.m');
            $dailyLabels[] = $dateString;

            $dayM2 = $orders->filter(function($order) use ($day) {
                return $order->created_at->day == $day;
            })->sum(fn($o) => $o->getTotalSquareAttribute());

            $dailyData[] = $dayM2;
        }
        // 7. Данные для годового графика (помесячная динамика)
        $yearlyLabels = [];
        $yearlyM2 = [];
        $yearlyMoney = [];

        for ($m = 1; $m <= 12; $m++) {
            $monthStart = \Carbon\Carbon::createFromDate($year, $m, 1)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();

            $monthOrders = Order::whereBetween('created_at', [$monthStart, $monthEnd])->get();

            $yearlyLabels[] = $monthStart->translatedFormat('M');
            $yearlyM2[] = round($monthOrders->sum('square_meters'), 2);
            $yearlyMoney[] = round($monthOrders->sum('total_price'), 0);
        }

        return view('admin.statistics', compact(
            'totalM2', 'totalMoney', 'actuallyPaid', 'debt',
            'statsByWorkshop', 'startOfMonth', 'month', 'year',
            'chartLabels', 'chartData', 'dailyLabels', 'dailyData',
            'yearlyLabels', 'yearlyM2', 'yearlyMoney'  // <-- ДОБАВЛЕНО
        ));
    }



}
